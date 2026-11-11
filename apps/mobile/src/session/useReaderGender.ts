import type { components } from '@remeslobot/contracts';
import { useSessionState } from './useSession';

/**
 * Rod toho, kdo aplikaci čte (`gender` z `/me`, #992): podle něj aplikace řekne „schválila jsi“.
 * `null`, dokud ho účet nemá; mluví se pak jako dosud.
 */
export type ReaderGender = components['schemas']['AccountGender'] | null;

/** Rod přihlášeného uživatele; před přihlášením `null`. */
export function useReaderGender(): ReaderGender {
  const state = useSessionState();

  return state.status === 'signedIn' ? state.me.gender : null;
}
