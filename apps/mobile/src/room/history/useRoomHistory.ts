import { useEffect, useState, useSyncExternalStore } from 'react';
import { coveredByOfflineBar } from '@/connectivity/coveredByOfflineBar';
import { useOnline } from '@/connectivity/useOnline';
import { useOnReconnect } from '@/connectivity/useOnReconnect';
import { useServices } from '@/services/ServicesContext';
import { RoomHistory, type RoomHistoryState } from './RoomHistory';
import { apiRoomSource } from './roomSource';

/**
 * Historie místnosti `roomId` firmy `companyId` z API: načte ji při zobrazení, zúžená na
 * zakázku `jobId` (z „Do místnosti“ u zakázky, 25b), nebo celá. Chybu v kódu při načítání
 * vyhodí při renderu, ať ji chytí error boundary a obrazovka se netočí donekonečna. Síťová chyba
 * nad zprávami, které už jsou vidět, bez signálu mlčí, výpadek řekne lišta (ADR 0043). Historie není
 * dotaz TanStack, po připojení ji obnoví `reconnected`.
 */
export function useRoomHistory(companyId: string, roomId: string, jobId: string | null): { state: RoomHistoryState; history: RoomHistory } {
  const { api } = useServices();
  const [history] = useState(() => new RoomHistory(apiRoomSource(api, companyId, roomId), jobId));
  const state = useSyncExternalStore(history.subscribe, history.state);
  const online = useOnline();

  useOnReconnect(history.reconnected);

  useEffect(() => {
    void history.load();
  }, [history]);

  if (state.crash) throw state.crash.error;

  return { state: coveredByOfflineBar(online, state.failure, state.messages !== null) ? { ...state, failure: null } : state, history };
}
