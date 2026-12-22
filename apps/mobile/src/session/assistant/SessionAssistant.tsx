import { useEffect, useRef, type ReactNode } from 'react';
import { isOnline } from '@/connectivity/onlineSignal';
import { useServices } from '@/services/ServicesContext';
import { useSessionState } from '@/session/useSession';
import { AssistantContext, defaultAssistant } from '@/ui/identity/assistant/assistantIdentity';

/**
 * Parťák firmy z přihlášení (`assistant` firmy v `/me`, #457) pro všechny obrazovky pod sebou. Aplikace
 * dnes pracuje s první firmou účtu (`HomeScreen`), proto i tady. Před přihlášením a u účtu bez firmy
 * platí výchozí parťák.
 */
export function SessionAssistant({ children }: { children: ReactNode }) {
  const state = useSessionState();
  const assistant = state.status === 'signedIn' ? state.me.companies[0]?.assistant : undefined;

  return <AssistantContext.Provider value={assistant ?? defaultAssistant}>{children}</AssistantContext.Provider>;
}

/**
 * Jméno parťáka mění jen parťák sám nástrojem ve svém tahu (výběr dvojice, #1649). Po konci každého
 * tahu, který skončil až za otevřeného rozhovoru, se proto `/me` tiše načte znovu, ať hlavička i texty
 * mluví novým jménem hned, ne až po restartu. Tiše: výpadek přihlášeného nevyhodí. Bez signálu se nevolá.
 */
export function useAssistantRefresh(endedTurns: ReadonlySet<string>): void {
  const { session } = useServices();
  const handled = useRef<Set<string>>(new Set(endedTurns));

  useEffect(() => {
    const fresh = [...endedTurns].filter((turn) => !handled.current.has(turn));
    if (fresh.length === 0) return;
    fresh.forEach((turn) => handled.current.add(turn));
    if (isOnline()) void session.refresh({ quiet: true });
  }, [endedTurns, session]);
}
