import { useLocalSearchParams } from 'expo-router';
import { RoomScreen } from '@/room/RoomScreen';

/** Místnost firmy `company` (`/companies/{company}/rooms/{room}?job={zakázka}`), #183. `key`: znovupoužitá trasa neukáže starou historii. */
export default function RoomRoute() {
  const { company, room, job } = useLocalSearchParams<{ company: string; room: string; job?: string }>();

  return <RoomScreen key={`${company}:${room}:${job ?? ''}`} companyId={company} roomId={room} jobId={job ?? null} />;
}
