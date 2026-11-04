import { useEffect, useState, useSyncExternalStore } from 'react';
import { useServices } from '../../services/ServicesContext';
import { RoomHistory, type RoomHistoryState } from './RoomHistory';
import { apiRoomSource } from './roomSource';

/**
 * Historie místnosti `roomId` firmy `companyId` z API: načte ji při zobrazení, zúžená na
 * zakázku `jobId` (z „Do místnosti“ u zakázky, 25b), nebo celá.
 */
export function useRoomHistory(companyId: string, roomId: string, jobId: string | null): { state: RoomHistoryState; history: RoomHistory } {
  const { api } = useServices();
  const [history] = useState(() => new RoomHistory(apiRoomSource(api, companyId, roomId), jobId));
  const state = useSyncExternalStore(history.subscribe, history.state);

  useEffect(() => {
    void history.load();
  }, [history]);

  return { state, history };
}
