import { useState, useSyncExternalStore } from 'react';
import { SignInLock } from './SignInLock';

/** Zámek přihlášení jedné obrazovky a jméno způsobu, který právě běží. */
export function useSignInLock(): { lock: SignInLock; running: string | null } {
  const [lock] = useState(() => new SignInLock());
  const running = useSyncExternalStore(lock.subscribe, lock.current);

  return { lock, running };
}
