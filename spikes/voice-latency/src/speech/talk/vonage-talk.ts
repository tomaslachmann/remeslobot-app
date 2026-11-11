// Varianta A (hlavní): Vonage talk do hovoru. Další věta čeká na odhadnutý konec předchozí,
// protože nový talk na stejné noze by ten běžící mohl přerušit (dokumentace to neuvádí).
// Barge-in: DELETE /v1/calls/{uuid}/talk zastaví přehrávání; další věty přerušené výměny se nepošlou.
import { deleteTalk, putTalk } from '../../vonage/talk.ts';
import { estimatedSpeechMs, type SpeechOutput } from '../speech.ts';

const busyUntil = new Map<string, number>();
const interruptedExchange = new Map<string, number>();

export const vonageTalk: SpeechOutput = {
  name: 'talk',
  async speak(text, context) {
    if (context.call === null) throw new Error('Vonage talk potřebuje UUID hovoru (?call= v adrese WebSocketu)');
    const call = context.call;
    if (context.exchange <= (interruptedExchange.get(call) ?? 0)) {
      const now = Date.now();
      return { text, sent_at: now, responded_at: now, speaking_until: now, barge_in: 'skipped' };
    }
    const waited = Math.max(0, (busyUntil.get(call) ?? 0) - Date.now());
    if (waited > 0) await new Promise((resolve) => setTimeout(resolve, waited));
    const sentAt = Date.now();
    const response = await putTalk(call, text);
    const respondedAt = Date.now();
    const speakingUntil = respondedAt + estimatedSpeechMs(text);
    busyUntil.set(call, speakingUntil);
    return {
      text,
      sent_at: sentAt,
      responded_at: respondedAt,
      speaking_until: speakingUntil,
      http: response.http,
      waited_ms: waited,
      ...(response.http >= 300 ? { error: response.message ?? 'talk selhal' } : {}),
    };
  },

  interrupt(context) {
    const call = context.call;
    if (call === null || (busyUntil.get(call) ?? 0) <= Date.now()) return null;
    busyUntil.set(call, Date.now());
    interruptedExchange.set(call, context.exchange);
    return deleteTalk(call).then((response) => ({ http: response.http }));
  },
};
