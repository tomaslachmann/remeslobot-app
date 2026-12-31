import type { RoleSpend } from '@remeslobot/contracts';
import type { Brain, BrainHandlers, BrainToolCall, ResponseOutcome } from '../brain.ts';

type HistoryItem = { itemId: string; role: 'caller' | 'assistant'; text: string };

/**
 * Mozek bez sítě a bez modelu: co volající řekl a co mozek odpoví, určí test. Historii relace vede jako
 * skutečný, takže je vidět, co v ní po smazání nebo zkrácení zbylo. Na testovacím nástroji nezávisí,
 * aby šel použít i v evalech hovoru (#1028).
 */
export function fakeBrain() {
  const history: HistoryItem[] = [];
  const created: { instructions: string | undefined }[] = [];
  const toolResults: { toolCallId: string; text: string }[] = [];
  const cancelled: string[] = [];
  const running = new Set<string>();
  const audio: Buffer[] = [];
  let connection: { config: Parameters<Brain>[0]; events: BrainHandlers; closed: boolean } | undefined;
  let ids = 0;

  const opened = () => {
    if (!connection) throw new Error('Relace mozku ještě není otevřená.');
    return connection;
  };
  /** Neznámou položku by odmítl i poskytovatel. */
  const position = (itemId: string) => {
    const index = history.findIndex((item) => item.itemId === itemId);
    if (index < 0) throw new Error('Položka v historii relace není.');
    return index;
  };
  const finish = (responseId: string, outcome: ResponseOutcome, spend: RoleSpend | null) => {
    running.delete(responseId);
    opened().events.responseFinished({ responseId, spend, ...outcome });
  };

  const open: Brain = (config, events) => {
    connection = { config, events, closed: false };

    return {
      audio: (pcm) => { audio.push(pcm); },
      createResponse: (instructions) => { created.push({ instructions }); },
      cancelResponse: (responseId) => {
        if (!running.has(responseId)) throw new Error('Zrušit jde jen běžící odpověď.');
        cancelled.push(responseId);
        finish(responseId, { status: 'cancelled' }, null);
      },
      returnToolResult: (toolCallId, text) => { toolResults.push({ toolCallId, text }); },
      deleteItem: (itemId) => { history.splice(position(itemId), 1); },
      truncateItem: (itemId, text) => { history[position(itemId)]!.text = text; },
      close: () => { opened().closed = true; },
    };
  };

  return {
    open, history, created, cancelled, toolResults, audio,
    get config() { return opened().config; },
    get closed() { return opened().closed; },
    /** Události napřímo, i zdvojené a pozdní. */
    get events() { return opened().events; },

    /** Celá promluva volajícího; `null` je promluva bez přepisu. */
    hear(text: string | null) {
      const itemId = `caller-${++ids}`;
      const { events } = opened();
      events.speechStarted({ itemId });
      events.speechStopped({ itemId });
      history.push({ itemId, role: 'caller', text: text ?? '' });
      events.callerTranscribed({ itemId, text });

      return itemId;
    },

    /** Odpověď po kouscích: mezi `write` a `finish` může test skočit do řeči nebo čekat. */
    respond() {
      const responseId = `response-${++ids}`;
      const itemId = `assistant-${ids}`;
      const { events } = opened();
      let item: HistoryItem | undefined;
      running.add(responseId);
      events.responseStarted({ responseId });

      return {
        responseId, itemId,
        write(text: string) {
          if (!item) history.push(item = { itemId, role: 'assistant', text: '' });
          item.text += text;
          events.textDelta({ responseId, itemId, text });
        },
        finish(toolCalls: BrainToolCall[] = [], spend: RoleSpend | null = null) {
          if (item) events.textFinished({ responseId, itemId, text: item.text });
          finish(responseId, { status: 'completed', toolCalls }, spend);
        },
      };
    },
  };
}
