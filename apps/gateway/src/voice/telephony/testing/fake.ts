import { randomUUID } from 'node:crypto';
import { vi } from 'vitest';
import { callJournal } from '../../calls/journal.ts';
import type { Call } from '../telephony.ts';

/** Test automatu (#252) může oddělit povel k zavěšení od události ukončení od operátora. */
export function fakeCall(from: string | null, to: string) {
  const end = new AbortController();
  const call = {
    id: randomUUID(), from, to, journal: callJournal(from), ended: end.signal,
    hangup: vi.fn<Call['hangup']>().mockResolvedValue(undefined),
    transfer: vi.fn<Call['transfer']>().mockResolvedValue(undefined),
  } satisfies Call;
  return { call, finish: () => end.abort() };
}
