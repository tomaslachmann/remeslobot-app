import { useLocalSearchParams } from 'expo-router';
import { RoomScreen } from '@/room/RoomScreen';

/** Místnost firmy `company` (`/companies/{company}/rooms/{room}?job={zakázka}`), #183; `write=1` ji otevře rovnou k psaní („Napíšu sám“ z karty, #184). `key`: znovupoužitá trasa neukáže starou historii a po „Napíšu sám“ dá kurzor do pole i v už otevřené místnosti. */
export default function RoomRoute() {
  const { company, room, job, write } = useLocalSearchParams<{ company: string; room: string; job?: string; write?: string }>();

  return <RoomScreen key={`${company}:${room}:${job ?? ''}:${write ?? ''}`} companyId={company} roomId={room} jobId={job ?? null} writing={write === '1'} />;
}
