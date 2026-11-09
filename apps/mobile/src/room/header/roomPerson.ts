import { personAvatar } from '@/people/avatar/personAvatar';
import { fullName, shortName } from '@/people/names/personNames';
import type { Room } from '@/room/history/roomSource';
import { roomTexts } from '@/room/roomTexts';

/**
 * Člověk místnosti pro hlavičku: avatar ({@link personAvatar}) a celé jméno.
 */
export function roomPerson(room: Room): { personId: string; name: string; initial: string } {
  return { ...personAvatar(room.person, room.id), name: fullName(room.person) };
}

/**
 * Řádka pod jménem (17a): celá místnost říká krátkým jménem, kdo zprávy vidí, zúžená zakázku.
 * Bez kanálu (`channels` prázdné) zprávy nikdo nevidí, ať je člověk jakýkoli (rozhodnutí manažera k #458). Jméno zakázky přichází z API (`jobs[].title`).
 */
export function roomContext(room: Room, jobId: string | null): string {
  const job = room.jobs.find((each) => each.id === jobId);

  if (job !== undefined) {
    return roomTexts.narrowed(job.title);
  }

  return room.channels.length === 0 ? roomTexts.nobody(shortName(room.person)) : roomTexts.everyone(shortName(room.person));
}
