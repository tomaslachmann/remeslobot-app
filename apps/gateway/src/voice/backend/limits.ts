import type { PhoneRequest } from '../../logging/logger.ts';
import type { RetryLimit } from '../http/post.ts';

export type PhoneLimits = Record<PhoneRequest, RetryLimit>;

/** Hodnoty jsou odhad pro pilot, žádné měření za nimi není. */
export const PHONE_LIMITS: PhoneLimits = {
  // Na odpověď volající čeká (vyzvání, ticho v hovoru): nejdéle 5,25 s i s opakováním.
  open_call: { attemptMs: 2_500, waitsMs: [0, 250] },
  call_tool: { attemptMs: 2_500, waitsMs: [0, 250] },
  // Tady volající nečeká. Delší výpadek přečká /end s nedoručenými záznamy (#1017).
  utterance: { attemptMs: 5_000, waitsMs: [0, 250, 1_000] },
  reply: { attemptMs: 5_000, waitsMs: [0, 250, 1_000] },
  end_call: { attemptMs: 10_000, waitsMs: [0, 250, 1_000] },
};
