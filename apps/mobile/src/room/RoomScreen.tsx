import { useRouter } from 'expo-router';
import { useState } from 'react';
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
 * a zúžení na zakázku. Pilulka Báry vrátí zpět do rozhovoru.
 */
export function RoomScreen({ companyId, roomId, jobId }: Props) {
  const router = useRouter();
  const { state, history } = useRoomHistory(companyId, roomId, jobId);
  const [now] = useState(() => new Date());

  return (
    <RoomView
      state={state}
      now={now}
      onBack={() => router.back()}
      onNarrow={(job) => void history.narrow(job)}
      onOlder={() => void history.older()}
      onRetry={() => void history.retry()}
    />
  );
}
