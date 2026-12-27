import type { callJournal } from '../../calls/journal.ts';
import { SpeechFailed, type SpeechSynthesizer, type SpeechUsage } from '../speech.ts';
import { phoneFrames } from './frames.ts';
import { withStallLimit } from './stall.ts';

type Segment = { responseId: string; segmentId: number };
export type SpeechItem = Segment & ({ kind: 'audio'; pcm: Buffer } | { kind: 'segment_end' });

/** Hlas hovoru z konfigurace. Model jde jen do deníku, syntéza už ho má v sobě. */
export type PhoneVoice = {
  voice: string;
  language: string;
  model: string;
  /** Nejdelší ticho poskytovatele. První zvuk chodí do 0,5 s, 3 s má i hlídač mozku (spike #18). */
  stallLimitMs?: number;
};

/** Mez anomálie ze spiku #18: dvojnásobek 1,9 zvukového tokenu na znak a vteřina navíc, 25 tokenů = 1 s. */
const longestExpected = (text: string) => (2 * 1.9 * text.length) / 25 + 1;

/**
 * Jedna odpověď hovoru. Každý write dostane hotový úsek od kontroly vět (#1041).
 * Vrací příslib jeho zařazení do fronty (#1010), nikoli dohrání. Po zrušení se tiše splní, po chybě
 * odmítne původní chybou; tu dostane i end. Zápis po end je chyba volajícího.
 */
export function phoneResponse(
  responseId: string,
  synthesize: SpeechSynthesizer,
  enqueue: (item: SpeechItem) => void,
  journal: Pick<ReturnType<typeof callJournal>, 'speech'>,
  { voice, language, model, stallLimitMs = 3_000 }: PhoneVoice,
) {
  const cancel = new AbortController();
  const { signal } = cancel;
  let tail = Promise.resolve();
  let ended = false;
  let pending = 0;
  let nextId = 0;

  async function speak(text: string, segmentId: number) {
    if (signal.aborted) return;
    let usage: SpeechUsage | undefined;
    let frames = 0;
    let complete = false;
    let status: number | undefined;
    try {
      const audio = withStallLimit(synthesize, {
        text, voice, language, sampleRate: 24_000, signal,
        observe: (value) => { usage = value; },
      }, stallLimitMs);
      for await (const pcm of phoneFrames(audio)) {
        if (signal.aborted) return;
        enqueue({ kind: 'audio', responseId, segmentId, pcm });
        frames++;
      }
      if (signal.aborted) return;
      if (!frames) throw new SpeechFailed('speech_failed');
      enqueue({ kind: 'segment_end', responseId, segmentId });
      complete = true;
    } catch (error) {
      if (signal.aborted) return;
      if (error instanceof SpeechFailed) status = error.status;
      throw error;
    } finally {
      // Do deníku se nedostane text ani ID od poskytovatele.
      const seconds = frames / 50;
      journal.speech({ segmentId, model, seconds, complete, cancelled: signal.aborted && !complete, status, ...usage }, seconds > longestExpected(text));
    }
  }

  return {
    write(text: string) {
      if (ended) throw new Error('Odpověď je uzavřená.');
      const id = ++nextId;
      pending++;
      // Po chybě se další úseky nespustí, řetěz ji jen předá dál.
      tail = tail.then(() => speak(text, id)).finally(() => { pending--; });
      // Volající může čekat až na end.
      tail.catch(() => {});
      return tail;
    },
    end() {
      ended = true;
      return tail;
    },
    /** Skočení do řeči i konec hovoru: zruší i rozběhnutý požadavek u poskytovatele. */
    cancel() {
      cancel.abort();
    },
    get running() { return !signal.aborted && pending > 0; },
  };
}
