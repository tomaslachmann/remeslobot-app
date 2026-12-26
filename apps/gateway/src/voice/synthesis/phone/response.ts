import type { callJournal } from '../../calls/journal.ts';
import { SpeechFailed, type SpeechSynthesizer, type SpeechUsage } from '../speech.ts';
import { phoneFrames } from './frames.ts';

type Segment = { responseId: string; segmentId: number };
export type SpeechItem = Segment & ({ kind: 'audio'; pcm: Buffer } | { kind: 'segment_end' });

/**
 * Jedna odpověď hovoru. Každý write dostane hotový úsek od kontroly vět (#1041).
 * Vrací příslib jeho zařazení do fronty (#1010), nikoli dohrání. Chybu dostane i end.
 */
export function phoneResponse(
  responseId: string,
  synthesize: SpeechSynthesizer,
  enqueue: (item: SpeechItem) => void,
  journal: Pick<ReturnType<typeof callJournal>, 'speech'>,
  voice = 'Kore',
) {
  const cancel = new AbortController();
  const { signal } = cancel;
  let tail = Promise.resolve();
  let closed = false;
  let pending = 0;
  let nextId = 0;

  async function speak(text: string, segmentId: number) {
    if (signal.aborted) return;
    let usage: SpeechUsage | undefined;
    let frames = 0;
    let complete = false;
    try {
      const audio = synthesize({
        text, voice, language: 'cs-CZ', sampleRate: 24_000, signal,
        observe: (value) => { usage = value; },
      });
      for await (const pcm of phoneFrames(audio, signal)) {
        if (signal.aborted) return;
        enqueue({ kind: 'audio', responseId, segmentId, pcm });
        frames++;
      }
      if (signal.aborted) return;
      if (!frames) throw new SpeechFailed('speech_failed');
      enqueue({ kind: 'segment_end', responseId, segmentId });
      complete = true;
    } catch (error) {
      if (!signal.aborted) throw error;
    } finally {
      // Mez ze spiku #18. Do deníku se nedostane text ani ID od poskytovatele.
      const anomaly = complete && (usage?.outputTokens ?? 0) > 2 * 1.9 * text.length + 25;
      journal.speech(frames / 50, complete, usage, anomaly);
    }
  }

  return {
    write(text: string) {
      if (closed) throw new Error('Odpověď je uzavřená.');
      const id = ++nextId;
      pending++;
      tail = tail.then(() => speak(text, id)).finally(() => { pending--; });
      // Volající může čekat až na end. Selhání přitom musí zastavit všechny následující úseky.
      void tail.catch(() => { closed = true; });
      return tail;
    },
    end() {
      closed = true;
      return tail;
    },
    cancel() {
      closed = true;
      cancel.abort();
    },
    get running() { return !signal.aborted && pending > 0; },
  };
}
