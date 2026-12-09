import { useRouter } from 'expo-router';
import { useMemo, useState } from 'react';
import { useServices } from '@/services/ServicesContext';
import { apiAssignmentSource } from './assignment/assignmentSource';
import { useRoomAssignment } from './assignment/useRoomAssignment';
import { useRoomComposer } from './composer/useRoomComposer';
import { useRoomHistory } from './history/useRoomHistory';
import { RoomView } from './RoomView';

type Props = {
  companyId: string;
  roomId: string;
  /** Zakázka, na kterou je historie zúžená hned po otevření („Do místnosti“ u zakázky, 25b). */
  jobId: string | null;
};

/**
 * Obrazovka místnosti se zákazníkem (#183): historie z API s autorem a kanálem u každé zprávy
 * a zúžení na zakázku, psaní zákazníkovi (#184), přiřazení místnosti bez člověka (#477). Pilulka Báry vrátí zpět do rozhovoru.
 */
export function RoomScreen({ companyId, roomId, jobId }: Props) {
  const router = useRouter();
  const { api, newUuid } = useServices();
  const { state, history } = useRoomHistory(companyId, roomId, jobId);
  const composer = useRoomComposer(history, state.room, newUuid);
  const assignmentSource = useMemo(() => apiAssignmentSource(api, companyId, roomId), [api, companyId, roomId]);
  // Po přiřazení server čte místnost i pod starým ID z cílové místnosti člověka: hlavička i historie se načtou znovu.
  const assignment = useRoomAssignment(assignmentSource, newUuid, () => {
    history.refreshRoom();
    history.load();
  });
  const [now] = useState(() => new Date());

  return (
    <RoomView
      state={state}
      composer={composer}
      assignment={assignment}
      now={now}
      // Během požadavku se z místnosti neodchází, ať je neúspěch vidět a text se neztratí.
      onBack={() => {
        if (composer.busy) composer.explainBusy();
        else router.back();
      }}
      onNarrow={(job) => void history.narrow(job)}
      onOlder={() => void history.older()}
      onRetry={() => void history.retry()}
    />
  );
}
