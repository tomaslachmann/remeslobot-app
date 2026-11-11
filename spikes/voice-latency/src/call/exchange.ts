// Jedna výměna: promluva volajícího → (přemosťovací fráze) → odpověď (echo nebo model) → syntéza.
// Zapíše časové značky výměny.
import type { Journal } from '../metrics/journal.ts';
import type { ReplyStrategy, ReplyUsage, Turn } from '../reply/reply.ts';
import type { SpeechContext, SpeechOutput, SpeechTiming } from '../speech/speech.ts';
import type { TimedUtterance } from './track.ts';

export type ExchangeDeps = {
  reply: ReplyStrategy;
  speech: SpeechOutput;
  context: SpeechContext;
  journal: Journal;
  /** Okamžitá fráze hned po konci řeči, než doběhne odpověď (`?bridge=1`); null = bez ní. */
  bridge: string | null;
  /** Volá se s časem odeslání první věty do syntézy (hlídání ozvěny a nástupu zvuku). */
  firstSpeechSent(at: number): void;
};

export type ExchangeInput = {
  n: number;
  utterance: TimedUtterance;
  /** Promluva začala, zatímco mluvila Bára. */
  overlap: boolean;
  history: readonly Turn[];
};

export type ExchangeOutcome = { replyText: string | null; speakingUntil: number };

export async function runExchange(deps: ExchangeDeps, input: ExchangeInput): Promise<ExchangeOutcome> {
  const { utterance } = input;
  const replySentAt = Date.now();
  let firstTokenAt: number | null = null;
  let firstSentenceAt: number | null = null;
  let speakChain: Promise<void> = Promise.resolve();
  const timings: SpeechTiming[] = [];

  const speakSentence = async (text: string, at: number, bridge = false): Promise<void> => {
    try {
      const timing = await deps.speech.speak(text, deps.context);
      timings.push(bridge ? { ...timing, bridge: true } : timing);
    } catch (error) {
      const now = Date.now();
      timings.push({ text, sent_at: at, responded_at: now, speaking_until: now, error: (error as Error).message });
    }
  };

  if (deps.bridge !== null) {
    deps.firstSpeechSent(replySentAt);
    speakChain = speakSentence(deps.bridge, replySentAt, true);
  }

  let replyText: string | null = null;
  let usage: ReplyUsage | null = null;
  let failure: string | null = null;
  try {
    const result = await deps.reply.respond(input.history, {
      firstToken(at) {
        firstTokenAt ??= at;
      },
      sentence(text, at) {
        if (firstSentenceAt === null) {
          firstSentenceAt = at;
          if (deps.bridge === null) deps.firstSpeechSent(at);
        }
        speakChain = speakChain.then(() => speakSentence(text, at));
      },
    });
    replyText = result.text;
    usage = result.usage;
  } catch (error) {
    failure = (error as Error).message;
  }
  const replyDoneAt = Date.now();
  await speakChain;

  deps.journal.write({
    type: 'exchange',
    call: deps.context.call,
    n: input.n,
    mode: deps.reply.name,
    speech: deps.speech.name,
    voice: deps.context.voice,
    heard: utterance.text,
    trigger: utterance.trigger,
    overlap: input.overlap,
    bridge: deps.bridge,
    speech_start_at: utterance.speechStartAt,
    speech_end_at: utterance.speechEndAt,
    final_at: utterance.finalAt,
    first_interim_at: utterance.firstInterimAt,
    interim_count: utterance.interimCount,
    reply_sent_at: replySentAt,
    first_token_at: firstTokenAt,
    first_sentence_at: firstSentenceAt,
    reply_done_at: replyDoneAt,
    reply_text: replyText,
    usage,
    speak: timings,
    ...(failure === null ? {} : { error: failure }),
  });

  return { replyText, speakingUntil: Math.max(0, ...timings.map((timing) => timing.speaking_until)) };
}
