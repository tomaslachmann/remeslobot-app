// Varianta A (hlavní): Vonage talk do hovoru. Další věta čeká na odhadnutý konec předchozí,
// protože nový talk na stejné noze by ten běžící mohl přerušit (dokumentace to neuvádí).
import { putTalk } from '../../vonage/talk.ts';
import { estimatedSpeechMs, type SpeechOutput } from '../speech.ts';

const busyUntil = new Map<string, number>();

export const vonageTalk: SpeechOutput = {
  name: 'talk',
  async speak(text, context) {
    if (context.call === null) throw new Error('Vonage talk potřebuje UUID hovoru (?call= v adrese WebSocketu)');
    const waited = Math.max(0, (busyUntil.get(context.call) ?? 0) - Date.now());
    if (waited > 0) await new Promise((resolve) => setTimeout(resolve, waited));
    const sentAt = Date.now();
    const response = await putTalk(context.call, text);
    const respondedAt = Date.now();
    const speakingUntil = respondedAt + estimatedSpeechMs(text);
    busyUntil.set(context.call, speakingUntil);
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
};
