import { useCallback, useEffect, useState, useSyncExternalStore } from 'react';
import { isNetworkFailure } from '@/api/rejection';
import { useOnline } from '@/connectivity/useOnline';
import { useOnReconnect } from '@/connectivity/useOnReconnect';
import { useServices } from '@/services/ServicesContext';
import { RoomHistory, type RoomHistoryState } from './RoomHistory';
import { apiRoomSource } from './roomSource';

/**
 * Historie místnosti `roomId` firmy `companyId` z API: načte ji při zobrazení, zúžená na
 * zakázku `jobId` (z „Do místnosti“ u zakázky, 25b), nebo celá. Chybu v kódu při načítání
 * vyhodí při renderu, ať ji chytí error boundary a obrazovka se netočí donekonečna. Síťová chyba
 * nad zprávami, které už jsou vidět, bez signálu mlčí, výpadek řekne lišta (ADR 0043); po připojení
 * se neúspěšné načtení zkusí znovu. Historie není dotaz TanStack, sama se neobnoví.
 */
export function useRoomHistory(companyId: string, roomId: string, jobId: string | null): { state: RoomHistoryState; history: RoomHistory } {
  const { api } = useServices();
  const [history] = useState(() => new RoomHistory(apiRoomSource(api, companyId, roomId), jobId));
  const state = useSyncExternalStore(history.subscribe, history.state);
  const online = useOnline();
  const coveredByBar = !online && isNetworkFailure(state.failure) && state.messages !== null;

  useOnReconnect(
    useCallback(() => {
      if (isNetworkFailure(history.state().failure)) void history.retry();
    }, [history]),
  );

  useEffect(() => {
    void history.load();
  }, [history]);

  if (state.crash) throw state.crash.error;

  return { state: coveredByBar ? { ...state, failure: null } : state, history };
}
