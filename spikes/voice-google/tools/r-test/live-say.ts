// Test Ř přes Live API: jedna session na model a hlas, věta jako text (`realtimeInput.text`), zvuk
// do `turnComplete`. Instrukce: jen vyslovit text česky s rodilou výslovností (oddíl Language and
// Pronunciation ze s2s). Cena ze součtu `usageMetadata` (po každé generaci). Extended Thinking nejdřív řekne
// překlenutí („Podívám se na to.“) a větu až po přemýšlení v další generaci: proto po `turnComplete`
// čekáme `settleMs`, jestli nepřijde další zvuk.
import { languageSection } from '../../../voice-s2s/src/speech/language.ts';
import { gemini } from '../../src/config/gemini.ts';
import { audioParts, liveSetup, LiveSocket, type LiveMessage } from '../../src/gemini/live-socket.ts';
import { usageCostUsd } from '../../src/gemini/usage.ts';

const instructions = `Jsi hlas české asistentky. Mluv česky s rodilou českou výslovností. Každou zprávu, kterou dostaneš, vyslov přesně a celou, slovo od slova, nic nepřidávej ani neodpovídej.
${languageSection}`;

export type LiveSayResult = { pcm: Buffer; transcript: string; usd: number; usage: unknown };

export function liveSay(model: string, voice: string, text: string, settleMs = 0, timeoutMs = 60_000): Promise<LiveSayResult> {
  return new Promise((resolve, reject) => {
    const chunks: Buffer[] = [];
    let transcript = '';
    const usage: unknown[] = [];
    let settle: NodeJS.Timeout | null = null;
    let finished = false;
    const timer = setTimeout(() => finish(new Error('časový limit')), timeoutMs);
    const finish = (error: Error | null) => {
      if (finished) return;
      finished = true;
      clearTimeout(timer);
      if (settle !== null) clearTimeout(settle);
      socket.close();
      const usd = usage.reduce((total: number, entry) => total + (usageCostUsd(entry, gemini.livePrices[model]) ?? 0), 0);
      if (error !== null) reject(error);
      else resolve({ pcm: Buffer.concat(chunks), transcript, usd, usage });
    };
    const socket = new LiveSocket(liveSetup(model, voice, instructions, { outputAudioTranscription: {} }), {
      ready: () => socket.send({ realtimeInput: { text } }),
      message(message: LiveMessage) {
        const audio = audioParts(message);
        if (audio.length > 0 && settle !== null) clearTimeout(settle);
        chunks.push(...audio);
        transcript += message.serverContent?.outputTranscription?.text ?? '';
        if (message.usageMetadata !== undefined) usage.push(message.usageMetadata);
        if (!message.serverContent?.turnComplete) return;
        if (settleMs === 0) finish(null);
        else settle = setTimeout(() => finish(null), settleMs);
      },
      closed: (code, reason) => finish(code === 1000 ? null : new Error(`zavřeno ${code}: ${reason}`)),
      failed: (reason) => finish(new Error(reason)),
    });
  });
}
