import { useCallback, useState } from 'react';
import { useIdempotentWrite } from '../api/idempotency/useIdempotentWrite';
import type { RequestKey } from '../api/idempotency/RequestKey';
import { useServices } from '../services/ServicesContext';

/** Odhlášení z kterékoli obrazovky přihlášeného uživatele; chyba je text pro obrazovku. */
export function useSignOut(): { signOut: () => Promise<void>; busy: boolean; error: string | null } {
  const { session } = useServices();
  const [error, setError] = useState<string | null>(null);
  const action = useCallback((key: RequestKey) => session.signOut(key), [session]);
  const { run, busy } = useIdempotentWrite(action);

  const signOut = async () => {
    setError(null);
    const outcome = await run();
    if (outcome.status === 'rejected') setError(outcome.rejection.message);
  };

  return { signOut, busy, error };
}
