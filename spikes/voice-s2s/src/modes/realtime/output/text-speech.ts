// Hybrid: Realtime odpovídá textem (`output_modalities: ["text"]`) a text čte hlas z kanálu SpeechChannel
// (Azure Vlasta v azure-text.ts, Gemini TTS v gemini-text.ts), rovnou do Vonage. Skákání do řeči: zahodit
// frontu + `clear`, zrušit syntézu a `response.cancel`. Textová položka v historii zůstane celá (truncate je jen pro zvuk).
import { textOutputSection } from '../../../backend/output-prompt.ts';
import type { SpeechChannel, SpeechWriter } from '../../../speech/azure/speech-writer.ts';
import type { OutputDeps, VoiceOutput } from './output.ts';

export function textSpeechOutput({ outbound, send, log, spoken, option }: OutputDeps, channel: SpeechChannel): VoiceOutput {
  const writers = new Map<string, SpeechWriter>();
  let activeResponse: string | null = null;

  const writerFor = (responseId: string): SpeechWriter => {
    let writer = writers.get(responseId);
    if (writer === undefined) writers.set(responseId, (writer = channel.begin(responseId)));
    return writer;
  };

  return {
    session: { output_modalities: ['text'] },
    instructions: textOutputSection(option('prompt')),
    handle(event, at) {
      switch (event.type) {
        case 'response.created':
          activeResponse = String(event.response?.id);
          return false;
        case 'response.done':
          if (activeResponse === String(event.response?.id)) activeResponse = null;
          writers.get(String(event.response?.id))?.end();
          writers.delete(String(event.response?.id));
          return false;
        case 'response.output_text.delta':
          writerFor(String(event.response_id)).write(String(event.delta ?? ''));
          return true;
        case 'response.output_text.done':
          writerFor(String(event.response_id)).end();
          spoken(String(event.text ?? ''), String(event.response_id), String(event.item_id), at);
          return true;
        default:
          return false;
      }
    },
    bargeIn(at) {
      if (!outbound.playing && !channel.pending && activeResponse === null) return;
      writers.forEach((writer) => writer.cancel());
      writers.clear();
      const droppedMs = outbound.flush('speech_started');
      if (activeResponse !== null) send({ type: 'response.cancel', response_id: activeResponse });
      log('barge_flush', { at, response: activeResponse, dropped_ms: droppedMs, tts_pending: channel.pending });
    },
    close: () => channel.close(),
  };
}
