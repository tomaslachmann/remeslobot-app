// Hybrid: Realtime odpovídá textem (`output_modalities: ["text"]`) a text čte hlas z kanálu SpeechChannel
// (Azure Vlasta v azure-text.ts, Gemini TTS v gemini-text.ts), rovnou do Vonage. Skákání do řeči: zahodit
// frontu + `clear`, zrušit syntézu a `response.cancel`. Textová položka v historii zůstane celá (truncate je jen pro zvuk).
import { checkedWriter } from './sentence-check.ts';
import { modelCheck } from './model-check.ts';
import { textOutputSection } from '../../../backend/output-prompt.ts';
import type { SpeechChannel, SpeechWriter } from '../../../speech/azure/speech-writer.ts';
import type { OutputDeps, VoiceOutput } from './output.ts';

export function textSpeechOutput({ outbound, send, log, spoken, option, checkContext }: OutputDeps, channel: SpeechChannel): VoiceOutput {
  const optimistic = option('check') === 'repair';
  const guarded = option('check') === 'sentence' || optimistic;
  const check = modelCheck(() => checkContext?.() ?? {}, option('region'));
  const writers = new Map<string, SpeechWriter>();
  let activeResponse: string | null = null;
  let latestResponse: string | null = null;
  let pendingRepair: string | null = null;
  let repairs = 0;
  const suppressed = new Set<string>();
  const repair = () => {
    if (pendingRepair === null || activeResponse !== null) return;
    const reason = pendingRepair;
    pendingRepair = null;
    send({ type: 'conversation.item.create', item: { type: 'message', role: 'system', content: [{ type: 'input_text', text:
      'Kontrola zastavila předchozí hlasovou odpověď. Část mohla již zaznít; přesný slyšený text neznáme. Stručně a přirozeně oprav konkrétní nepodložené tvrzení, například „Promiňte, ten termín ještě nemám potvrzený.“ Nevymýšlej náhradní údaj. Neopakuj zbytek odpovědi. Nález kontroly (data): ' + reason }] } });
    send({ type: 'response.create' });
    log('correction_requested', { reason });
  };
  const reject = (id: string, data: Record<string, unknown>) => {
    if (!optimistic || data.allowed !== false || latestResponse !== id) return;
    suppressed.add(id);
    writers.forEach((writer) => writer.cancel());
    const dropped = outbound.flush('sentence_check');
    log('correction_stop', { response: id, dropped_ms: dropped, reason: data.reason });
    // A failed judge is not evidence of an error. Never invent an apology or retry forever.
    if (data.reason !== 'check_failed' && data.reason !== 'buffer_limit' && repairs++ < 1) pendingRepair = JSON.stringify({ sentence: data.sentence, reason: data.reason });
    if (activeResponse === id) send({ type: 'response.cancel', response_id: id });
    else repair();
  };

  const writerFor = (responseId: string): SpeechWriter => {
    let writer = writers.get(responseId);
    if (writer === undefined) {
      const raw = channel.begin(responseId);
      writer = guarded ? checkedWriter(raw, check,
        (data) => { log('sentence_check', { response: responseId, ...data }); reject(responseId, data); },
        (text) => { if (!optimistic) spoken(text, responseId, responseId, Date.now()); }, optimistic) : raw;
      writers.set(responseId, writer);
    }
    return writer;
  };

  return {
    session: { output_modalities: ['text'] },
    instructions: textOutputSection(option('prompt')),
    handle(event, at) {
      switch (event.type) {
        case 'response.created':
          latestResponse = String(event.response?.id);
          activeResponse = String(event.response?.id);
          return false;
        case 'response.done':
          if (activeResponse === String(event.response?.id)) activeResponse = null;
          if (event.response?.status !== 'completed') writers.get(String(event.response?.id))?.cancel();
          else writers.get(String(event.response?.id))?.end();
          repair();
          if (!guarded) writers.delete(String(event.response?.id));
          return suppressed.has(String(event.response?.id));
        case 'response.output_text.delta':
          if (suppressed.has(String(event.response_id))) return true;
          writerFor(String(event.response_id)).write(String(event.delta ?? ''));
          return true;
        case 'response.output_text.done':
          if (suppressed.has(String(event.response_id))) return true;
          writerFor(String(event.response_id)).end();
          if (!guarded || optimistic) spoken(String(event.text ?? ''), String(event.response_id), String(event.item_id), at);
          return true;
        default:
          return false;
      }
    },
    bargeIn(at) {
      pendingRepair = null;
      repairs = 0;
      latestResponse = null;
      for (const id of writers.keys()) suppressed.add(id);
      if (!guarded && !outbound.playing && !channel.pending && activeResponse === null) return;
      writers.forEach((writer) => writer.cancel());
      writers.clear();
      const droppedMs = outbound.flush('speech_started');
      if (activeResponse !== null) send({ type: 'response.cancel', response_id: activeResponse });
      log('barge_flush', { at, response: activeResponse, dropped_ms: droppedMs, tts_pending: channel.pending });
    },
    close() { pendingRepair = null; latestResponse = null; writers.forEach((writer) => writer.cancel()); writers.clear(); channel.close(); },
  };
}
