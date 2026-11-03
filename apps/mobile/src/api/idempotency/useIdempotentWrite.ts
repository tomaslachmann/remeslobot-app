import { useCallback, useRef, useState } from 'react';
import { useServices } from '../../services/ServicesContext';
import { networkFailure, rejected, type Rejected } from '../rejection';
import { IdempotentWrite } from './IdempotentWrite';

/**
 * Zápis spuštěný ťuknutím. Když spadne síť uprostřed, vrátí odmítnutí `network` a další ťuknutí
 * pošle tentýž idempotenční klíč ({@link IdempotentWrite}). Nic se neopakuje samo.
 */
export function useIdempotentWrite<A extends unknown[], R>(
  action: (headers: Record<string, string>, ...args: A) => Promise<R>,
): { run: (...args: A) => Promise<R | Rejected>; busy: boolean } {
  const { newIdempotencyKey } = useServices();
  const write = useRef<IdempotentWrite | null>(null);
  const [busy, setBusy] = useState(false);

  const run = useCallback(
    async (...args: A): Promise<R | Rejected> => {
      write.current ??= new IdempotentWrite(newIdempotencyKey);
      setBusy(true);
      try {
        return await write.current.run((headers) => action(headers, ...args));
      } catch {
        return rejected(networkFailure);
      } finally {
        setBusy(false);
      }
    },
    [action, newIdempotencyKey],
  );

  return { run, busy };
}
