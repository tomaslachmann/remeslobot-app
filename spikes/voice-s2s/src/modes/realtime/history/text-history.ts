// `history=text` (B1 a mini): po dokončeném kole nahradí zvukové položky konverzace volajícího i Báry
// textovými se stejným obsahem (přepis), na stejném místě: `conversation.item.create` s `previous_item_id`
// a pak `conversation.item.delete` (reference Realtime client events, 12. 11. 2026). Podle guides/
// voice-latency-cost změna historie ruší cache prefixu od místa změny; nahrazujeme proto jen konec historie.
import type { ServerEvent } from '../../../openai/event-socket.ts';
import type { RealtimeSession } from '../realtime-session.ts';
import type { HistoryStrategy } from './history.ts';

type Entry = { id: string; role: string; audio: boolean; text: string | null; final: boolean };

const AUDIO_PARTS = new Set(['input_audio', 'output_audio', 'audio']);
/** Typ textové části podle role (system/user `input_text`, assistant `output_text`). */
const TEXT_PART: Record<string, string> = { user: 'input_text', assistant: 'output_text' };

export class TextHistory implements HistoryStrategy {
  readonly #items: Entry[] = [];
  readonly #activeResponses = new Set<string>();

  observe(event: ServerEvent, session: RealtimeSession): void {
    switch (event.type) {
      case 'conversation.item.added':
        this.#added(event);
        return;
      case 'conversation.item.deleted':
        this.#remove(String(event.item_id));
        return;
      case 'conversation.item.input_audio_transcription.completed':
        this.#settle(String(event.item_id), String(event.transcript ?? ''), true, false);
        this.#flush(session);
        return;
      case 'response.created':
        this.#activeResponses.add(String(event.response?.id));
        return;
      case 'response.done':
        if (!this.#activeResponses.delete(String(event.response?.id))) return;
        for (const item of event.response?.output ?? []) {
          const part = (item.content ?? []).find((content: any) => AUDIO_PARTS.has(content.type) && typeof content.transcript === 'string');
          if (item.type === 'message' && part) this.#settle(String(item.id), String(part.transcript), event.response.status === 'completed', true);
        }
        this.#flush(session);
        return;
    }
  }

  #added(event: ServerEvent): void {
    const item = event.item ?? {};
    if (this.#items.some((entry) => entry.id === item.id)) return;
    const audio = item.type === 'message' && (item.content ?? []).some((part: any) => AUDIO_PARTS.has(part.type));
    const entry: Entry = { id: String(item.id), role: String(item.role ?? item.type), audio, text: null, final: false };
    const after = this.#items.findIndex((candidate) => candidate.id === event.previous_item_id);
    this.#items.splice(after + 1, 0, entry);
  }

  #remove(id: string): void {
    const index = this.#items.findIndex((entry) => entry.id === id);
    if (index >= 0) this.#items.splice(index, 1);
  }

  /** `audio`: odpověď Báry má zvukovou část až v response.done (při conversation.item.added je ještě prázdná). */
  #settle(id: string, text: string, final: boolean, audio: boolean): void {
    const entry = this.#items.find((candidate) => candidate.id === id);
    if (entry === undefined) return;
    entry.audio ||= audio;
    entry.text = text;
    entry.final = final;
  }

  /** Nahradí zvukové položky s finálním přepisem, mimo poslední položku a jen mezi odpověďmi. */
  #flush(session: RealtimeSession): void {
    if (this.#activeResponses.size > 0) return;
    this.#items.slice(0, -1).forEach((entry) => {
      if (!entry.audio || !entry.final || entry.text === null || TEXT_PART[entry.role] === undefined) return;
      const index = this.#items.indexOf(entry);
      const previous = this.#items[index - 1]?.id ?? 'root';
      const id = `t${entry.id}`.slice(0, 32);
      session.send({
        type: 'conversation.item.create',
        previous_item_id: previous,
        item: { id, type: 'message', role: entry.role, content: [{ type: TEXT_PART[entry.role], text: entry.text }] },
      });
      session.send({ type: 'conversation.item.delete', item_id: entry.id });
      this.#items[index] = { id, role: entry.role, audio: false, text: entry.text, final: true };
      session.log('history_replaced', { item: entry.id, role: entry.role, chars: entry.text.length });
    });
  }
}
