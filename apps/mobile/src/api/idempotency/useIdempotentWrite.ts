import { useCallback, useRef, useState } from 'react';
import { useServices } from '../../services/ServicesContext';
import { networkFailure, rejected, type Rejected } from '../rejection';
import { IdempotentWrite } from './IdempotentWrite';
import type { RequestKey } from './RequestKey';

/**
 * Akce spuštěná ťuknutím. Když spadne síť uprostřed, vrátí odmítnutí `network` a další ťuknutí
 * pošle tentýž idempotenční klíč ({@link IdempotentWrite}). `reset` po změně vstupu. Nic se
 * neopakuje samo.
 */
export function useIdempotentWrite<A extends unknown[], R>(
  action: (key: RequestKey, ...args: A) => Promise<R>,
): { run: (...args: A) => Promise<R | Rejected>; busy: boolean; reset: () => void } {
  const { newUuid } = useServices();
  const write = useRef<IdempotentWrite | null>(null);
  const [busy, setBusy] = useState(false);

  const run = useCallback(
    async (...args: A): Promise<R | Rejected> => {
      setBusy(true);
      try {
        write.current ??= new IdempotentWrite(newUuid);

        return await write.current.run((key) => action(key, ...args));
      } catch {
        return rejected(networkFailure);
      } finally {
        setBusy(false);
      }
    },
    [action, newUuid],
  );
  const reset = useCallback(() => write.current?.reset(), []);

  return { run, busy, reset };
}
