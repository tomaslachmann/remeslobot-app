import { useRouter } from 'expo-router';
import { useMemo, useState } from 'react';
import { useServices } from '@/services/ServicesContext';
import { apiAssignmentSource } from './assignment/assignmentSource';
import { apiUnassignSource } from './assignment/unassign/unassignSource';
import { useRoomUnassign } from './assignment/unassign/useRoomUnassign';
import { useRoomAssignment } from './assignment/useRoomAssignment';
import { useRoomComposer } from './composer/useRoomComposer';
import { useRoomHistory } from './history/useRoomHistory';
import { apiReplyModeSource } from './replyMode/replyModeSource';
import { useRoomReplyMode } from './replyMode/useRoomReplyMode';
import { RoomView } from './RoomView';

type Props = {
  companyId: string;
  roomId: string;
  /** Zakázka, na kterou je historie zúžená hned po otevření („Do místnosti“ u zakázky, 25b). */
  jobId: string | null;
  /** Otevřeno volbou „Napíšu sám“ z karty v rozhovoru (#184): pole pro zprávu má hned kurzor. */
  writing?: boolean;
};

/**
 * Obrazovka místnosti se zákazníkem (#183): historie z API s autorem a kanálem u každé zprávy
 * a zúžení na zakázku, psaní zákazníkovi a „Mluvím jen já“ (#184), přiřazení místnosti bez člověka (#477) a jeho vrácení (#479). Pilulka Báry vrátí zpět do rozhovoru.
 */
export function RoomScreen({ companyId, roomId, jobId, writing = false }: Props) {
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
  const unassignSource = useMemo(() => apiUnassignSource(api, companyId), [api, companyId]);
  const unassign = useRoomUnassign(unassignSource, newUuid, (returnedId) => {
    history.refreshRoom();
    if (returnedId === roomId) {
      // Věta, komu zprávy téhle místnosti patří, po vrácení neplatí a schovala by nové přiřazení.
      assignment.dismiss();
      assignment.dismissConflict();
    }
    // Obrazovka otevřená pod vrácenou místností už zakázky člověka nemá, zúžení na ně by nic nenašlo.
    if (returnedId === roomId && state.jobId !== null) history.narrow(null);
    else history.load();
  });
  const replyModeSource = useMemo(() => apiReplyModeSource(api, companyId, roomId), [api, companyId, roomId]);
  const replyMode = useRoomReplyMode(state.room, replyModeSource, newUuid, history.refreshRoom);
  const [now] = useState(() => new Date());

  return (
    <RoomView
      state={state}
      composer={composer}
      assignment={assignment}
      unassign={unassign}
      replyMode={replyMode}
      writing={writing}
      now={now}
      // Během požadavku se z místnosti neodchází, ať je výsledek nebo neúspěch vidět a text se neztratí.
      onBack={() => {
        if (composer.busy) composer.explainBusy();
        else if (unassign.busy) unassign.explainBusy();
        else router.back();
      }}
      onNarrow={(job) => void history.narrow(job)}
      onOlder={() => void history.older()}
      onRetry={() => void history.retry()}
      openRoom={(id) => (id === roomId ? null : () => router.push({ pathname: '/(app)/companies/[company]/rooms/[room]', params: { company: companyId, room: id } }))}
    />
  );
}
