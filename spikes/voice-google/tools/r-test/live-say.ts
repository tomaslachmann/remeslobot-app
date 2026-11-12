// Test Ř přes Live API: jedna session na model a hlas, zvuk do `turnComplete`. Instrukce: jen vyslovit text
// česky s rodilou výslovností (oddíl Language and Pronunciation ze s2s). Věta jde jako `realtimeInput.text`;
// Extended Thinking na ni jen řekne překlenutí („Podívám se na to.“) a větu nevysloví, proto u modelů
// s úrovní přemýšlení jde jako `clientContent` s pokynem „Vyslov přesně:“. Cena ze součtu `usageMetadata`.
import { languageSection } from '../../../voice-s2s/src/speech/language.ts';
import { gemini } from '../../src/config/gemini.ts';
import { audioParts, liveSetup, LiveSocket, type LiveMessage } from '../../src/gemini/live-socket.ts';
import { usageCostUsd } from '../../src/gemini/usage.ts';

const instructions = `Jsi hlas české asistentky. Mluv česky s rodilou českou výslovností. Každou zprávu, kterou dostaneš, vyslov přesně a celou, slovo od slova, nic nepřidávej ani neodpovídej.
${languageSection}`;

export type LiveSayResult = { pcm: Buffer; transcript: string; usd: number };

const prompt = (model: string, text: string): LiveMessage =>
  gemini.liveThinking[model] === undefined
    ? { realtimeInput: { text } }
    : { clientContent: { turns: [{ role: 'user', parts: [{ text: `Vyslov přesně: ${text}` }] }], turnComplete: true } };

export function liveSay(model: string, voice: string, text: string, timeoutMs = 60_000): Promise<LiveSayResult> {
  return new Promise((resolve, reject) => {
    const chunks: Buffer[] = [];
    let transcript = '';
    let usd = 0;
    let finished = false;
    const timer = setTimeout(() => finish(new Error('časový limit')), timeoutMs);
    const finish = (error: Error | null) => {
      if (finished) return;
      finished = true;
      clearTimeout(timer);
      socket.close();
      if (error !== null) reject(error);
      else resolve({ pcm: Buffer.concat(chunks), transcript, usd });
    };
    const socket = new LiveSocket(liveSetup(model, voice, instructions, { outputAudioTranscription: {} }), {
      ready: () => socket.send(prompt(model, text)),
      message(message: LiveMessage) {
        chunks.push(...audioParts(message));
        transcript += message.serverContent?.outputTranscription?.text ?? '';
        if (message.usageMetadata !== undefined) usd += usageCostUsd(message.usageMetadata, gemini.livePrices[model]) ?? 0;
        if (message.serverContent?.turnComplete) finish(null);
      },
      closed: (code, reason) => finish(code === 1000 ? null : new Error(`zavřeno ${code}: ${reason}`)),
      failed: (reason) => finish(new Error(reason)),
    });
  });
}
