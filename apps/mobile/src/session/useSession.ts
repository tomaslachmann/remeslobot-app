import { useSyncExternalStore } from 'react';
import { useServices } from '../services/ServicesContext';
import type { SessionState } from './Session';

export function useSessionState(): SessionState {
  const { session } = useServices();

  return useSyncExternalStore(session.subscribe, session.getState);
}
