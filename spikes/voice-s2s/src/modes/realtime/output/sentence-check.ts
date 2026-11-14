import type { SpeechWriter } from '../../../speech/azure/speech-writer.ts';
import type { JudgeContext } from './judge-context.ts';

export type Verdict = { allowed: boolean; reason: string };

export type Check = (
  sentence: string,
  approved: string,
  signal: AbortSignal,
  context: JudgeContext,
) => Promise<Verdict>;

export type CheckedSpeechWriter = SpeechWriter & {
  /** Resolves after all queued checks finish, including after cancellation. */
  settled: Promise<void>;
};

/**
 * Checks sentences sequentially, preserving their original order.
 *
 * Blocking mode: only approved sentences are sent to TTS.
 * Optimistic mode (check=repair): text is sent to TTS immediately;
 * the owner handles a rejection and stops audio at a natural boundary.
 * This module must not truncate optimistic audio itself.
 */
export function checkedWriter(
  writer: SpeechWriter,
  check: Check,
  report: (data: Record<string, unknown>) => void,
  accepted: (text: string) => void,
  optimistic = false,
  snapshot: () => JudgeContext = () => ({ responseId: 'legacy', phase: 'conversation', instructions: '', profile: null, callerTurns: [], generatedAssistantTurns: [], toolResults: [] }),
): CheckedSpeechWriter {
  const controller = new AbortController();
  let buffer = '';
  let approved = '';
  let stopped = false;
  let ended = false;
  let queue: Promise<void> = Promise.resolve();

  let resolveSettled!: () => void;
  const settled = new Promise<void>((resolve) => {
    resolveSettled = resolve;
  });
  let settlementScheduled = false;

  const settleAfterQueue = (): void => {
    if (settlementScheduled) return;
    settlementScheduled = true;
    void queue.then(resolveSettled, resolveSettled);
  };

  const failClosed = (
    reason: string,
    sentence: string,
    checkMs?: number,
    waitMs?: number,
  ): void => {
    if (stopped) return;

    try {
      report({
        allowed: false,
        reason,
        sentence,
        ...(checkMs === undefined ? {} : { check_ms: checkMs }),
        ...(waitMs === undefined ? {} : { wait_ms: waitMs }),
      });
    } catch {
      // Reporting failures must not turn rejection into approval.
    }

    if (stopped) return; // The owner may have cancelled during report().
    stopped = true;
    controller.abort();

    if (!optimistic) writer.end();
    // For optimistic output, the owner stops playback at a safe boundary.
    settleAfterQueue();
  };

  const enqueue = (sentence: string): void => {
    if (stopped || !sentence.trim()) return;

    const queuedAt = performance.now();
    let context: JudgeContext;
    try {
      // Freeze evidence at the sentence boundary, not when the check runs.
      context = structuredClone(snapshot());
    } catch {
      failClosed('check_failed', sentence, 0, performance.now() - queuedAt);
      return;
    }

    queue = queue.then(async () => {
      if (stopped) return;

      const startedAt = performance.now();
      try {
        const verdict = await check(sentence, approved, controller.signal, context);
        if (stopped) return; // Interrupted during the external request.

        report({
          ...verdict,
          sentence,
          check_ms: performance.now() - startedAt,
          wait_ms: performance.now() - queuedAt,
        });
        if (stopped) return; // The owner may cancel during report().

        if (!verdict.allowed) {
          stopped = true;
          controller.abort();
          if (!optimistic) writer.end();
          // Optimistic playback will be stopped by the owner, not here.
          settleAfterQueue();
          return;
        }

        approved += sentence;
        if (!optimistic) writer.write(sentence);
        accepted(sentence);
      } catch {
        if (!stopped) {
          failClosed(
            'check_failed',
            sentence,
            performance.now() - startedAt,
            performance.now() - queuedAt,
          );
        }
      }
    }).catch(() => {
      // Do not leave a rejected queue promise that skips later cleanup.
      failClosed('check_failed', sentence, 0, performance.now() - queuedAt);
    });
  };

  return {
    settled,

    write(text: string): void {
      if (stopped || ended) return;

      if (optimistic) writer.write(text);
      buffer += text;

      // Conservative split: do not break decimals, dates or abbreviations.
      const boundary = /[!?](?=\s)|(?<!\d)\.(?=\s+[A-ZÁČĎÉĚÍŇÓŘŠŤÚŮÝŽ])/u;
      let match: RegExpExecArray | null;
      while (!stopped && (match = boundary.exec(buffer)) !== null) {
        const end = match.index + 1;
        const sentence = buffer.slice(0, end);

        if (/\b(?:např|tj|tzv|resp|atd|Ing|Mgr|Dr|p)\.$/u.test(sentence)) break;

        enqueue(sentence);
        buffer = buffer.slice(end);
      }

      if (!stopped && buffer.length > 8_000) {
        failClosed('buffer_limit', buffer);
      }
    },

    end(): void {
      if (stopped || ended) {
        settleAfterQueue();
        return;
      }
      ended = true;
      enqueue(buffer);
      buffer = '';

      if (optimistic) {
        // TTS may finish while the independent judge is still working.
        writer.end();
      } else {
        queue = queue.then(() => {
          if (!stopped) writer.end();
        });
      }
      settleAfterQueue();
    },

    cancel(): void {
      if (stopped && ended) {
        settleAfterQueue();
        return;
      }
      stopped = true;
      ended = true;
      buffer = '';
      controller.abort();
      writer.cancel();
      settleAfterQueue();
    },
  };
}
