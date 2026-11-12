// Režim B2 (`voice`, W8): gpt-realtime jen jako ucho a hlas. VAD a přepis z Realtime (create_response vypnuté),
// odpověď od mozku z registru src/brains (výchozí Haiku, `?backend=`) se streamem: každou hotovou větu hned
// vyslovit přes response.create s prázdným kontextem a instrukcí „řekni přesně“ (vzor „Create responses with
// no context“). Realtime smí mít jen jednu aktivní odpověď, proto věty jdou frontou v pořadí. Stejný prompt,
// profil a nástroje jako pipeline. Doslovnost měříme porovnáním věty s přepisem toho, co Realtime řekl.
import { SentenceChunker } from '../../../../../voice-latency/src/reply/model/sentences.ts';
import { textBrainInstructions } from '../../../backend/output-prompt.ts';
import { brainNamed } from '../../../brains/brain.ts';
import { profileInstructions } from '../../../callers/profile-prompt.ts';
import { compareVerbatim } from '../../../metrics/verbatim.ts';
import { languageSection } from '../../../speech/language.ts';
import { toolsFor } from '../../../tools/registry.ts';
import type { CallContext, ModeSession, VoiceMode } from '../../mode.ts';
import { openRealtime, type RealtimeSession, type RealtimeVariant } from '../realtime-session.ts';

// Oddíl o jazyce a výslovnosti přidá výstup (output/model-audio.ts).
const voiceInstructions = `Jsi jen hlas české asistentky Báry. Nic nevymýšlej a na nic neodpovídej sama. Vždy vyslov přesně a celý text, který dostaneš, česky, s přirozenou českou výslovností, klidně a přátelsky.`;

const sayExactly = (text: string) =>
  `Vyslov česky přesně tento text, slovo od slova. Nic nepřidávej, nevynechávej ani neměň:\n${text}\n${languageSection}`;

function open(context: CallContext): ModeSession {
  const { call, journal } = context;
  const brainName = context.option('backend') ?? 'haiku';
  const brain = brainNamed(brainName, {
    system: `${textBrainInstructions(context.option('prompt'))}${profileInstructions(context.profile)}`,
    tools: toolsFor(context.option('tools')),
    effort: context.option('effort'),
    context: { call, journal, mode: 'voice', hangUp: context.hangUp },
  });
  const queue: { n: number; text: string }[] = [];
  const intended: { n: number; text: string }[] = [];
  let speaking = false;
  let running: AbortController | null = null;
  let turn = 0;

  function next(session: RealtimeSession): void {
    if (speaking || queue.length === 0) return;
    const sentence = queue.shift()!;
    speaking = true;
    intended.push(sentence);
    session.send({ type: 'response.create', response: { input: [], instructions: sayExactly(sentence.text), tools: [], metadata: { turn: String(sentence.n) } } });
  }

  async function answer(text: string, itemId: string, heardAt: number, session: RealtimeSession): Promise<void> {
    running?.abort();
    const abort = (running = new AbortController());
    const n = ++turn;
    const chunkers = new Map<number, SentenceChunker>();
    const chunker = (round: number) => chunkers.get(round) ?? chunkers.set(round, new SentenceChunker()).get(round)!;
    let firstTextAt: number | null = null;
    const say = (sentence: string) => {
      if (abort.signal.aborted || n !== turn) return;
      queue.push({ n, text: sentence });
      next(session);
    };
    try {
      await brain.turn(
        text,
        {
          text(delta, round) {
            firstTextAt ??= Date.now();
            chunker(round).push(delta).forEach(say);
          },
          roundDone(round) {
            const rest = chunker(round).flush();
            if (rest !== null) say(rest);
          },
        },
        abort.signal,
      );
    } catch (error) {
      if (!abort.signal.aborted) session.log('backend_error', { turn: n, reason: (error as Error).message });
    } finally {
      session.log('brain_turn', { brain: brainName, model: brain.model, turn: n, item: itemId, first_text_ms: firstTextAt && firstTextAt - heardAt, aborted: abort.signal.aborted });
    }
  }

  const variant: RealtimeVariant = {
    name: 'voice',
    label: 'verbatim',
    createResponse: false,
    session: () => ({ instructions: voiceInstructions, tools: [] }),
    transcribed(text, itemId, at, session) {
      if (text.trim() !== '') void answer(text, itemId, at, session);
    },
    observe(event, session) {
      // Volající mluví: zahodit nevyslovené věty a zrušit mozek (zvuk zastaví výstup sám).
      if (event.type === 'input_audio_buffer.speech_started') {
        queue.length = 0;
        running?.abort();
      }
      if (event.type === 'response.done') {
        speaking = false;
        next(session);
      }
    },
    spoken(text, responseId, _at, session) {
      const expected = intended.shift();
      if (expected === undefined) return;
      session.log('verbatim', { turn: expected.n, response: responseId, intended: expected.text, spoken: text, ...compareVerbatim(expected.text, text) });
    },
  };
  return openRealtime(variant, context);
}

export const voiceMode: VoiceMode = { name: 'voice', open };
