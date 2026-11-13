import type { SpeechWriter } from '../../../speech/azure/speech-writer.ts';

export type Verdict = { allowed: boolean; reason: string };
export type Check = (sentence: string, approved: string, signal: AbortSignal) => Promise<Verdict>;

/** Serial checks preserve order. Nothing reaches the writer before approval. */
export function checkedWriter(writer: SpeechWriter, check: Check, report: (data: Record<string, unknown>) => void, accepted: (text: string) => void, optimistic = false): SpeechWriter {
  const controller = new AbortController();
  let buffer = '', approved = '', stopped = false, ended = false;
  let queue = Promise.resolve();
  const enqueue = (sentence: string) => {
    if (!sentence.trim()) return;
    const queued = performance.now();
    queue = queue.then(async () => {
      if (stopped) return;
      const started = performance.now();
      try {
        const verdict = await check(sentence, approved, controller.signal);
        if (stopped) return;
        report({ ...verdict, sentence, check_ms: performance.now() - started, wait_ms: performance.now() - queued });
        if (!verdict.allowed) {
          stopped = true;
          controller.abort();
          writer.end(); // retain already approved speech; discard this and all later sentences
          return;
        }
        approved += sentence;
        if (!optimistic) writer.write(sentence);
        accepted(sentence);
      } catch {
        if (!stopped) report({ allowed: false, reason: 'check_failed', check_ms: performance.now() - started });
        stopped = true;
        writer.end();
      }
    });
  };
  return {
    write(text) {
      if (stopped || ended) return;
      if (optimistic) writer.write(text);
      buffer += text;
      // Conservative boundary: do not split decimal numbers, dates or common abbreviations.
      const boundary = /[!?](?=\s)|(?<!\d)\.(?=\s+[A-ZÁČĎÉĚÍŇÓŘŠŤÚŮÝŽ])/u;
      let match: RegExpExecArray | null;
      while ((match = boundary.exec(buffer)) !== null) {
        const end = match.index + 1;
        const sentence = buffer.slice(0, end);
        if (/\b(?:např|tj|tzv|resp|atd|Ing|Mgr|Dr|p)\.$/u.test(sentence)) break;
        enqueue(sentence);
        buffer = buffer.slice(end);
      }
      if (buffer.length > 8000) { stopped = true; controller.abort(); writer.end(); report({ allowed: false, reason: 'buffer_limit' }); }
    },
    end() { if (stopped || ended) return; ended = true; enqueue(buffer); buffer = ''; if (optimistic) writer.end(); else queue = queue.then(() => { if (!stopped) writer.end(); }); },
    cancel() { stopped = true; buffer = ''; controller.abort(); writer.cancel(); },
  };
}
