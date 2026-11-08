import { fullName, shortName } from '@/people/names/personNames';
import type { Room } from '@/room/history/roomSource';
import { roomTexts } from '@/room/roomTexts';

/**
 * Člověk místnosti pro hlavičku: ID pro barvu (bez člověka místnost), celé jméno a iniciála z API.
 * Bez iniciály od modelu je avatar jen barva; aplikace si ji neodvozuje (ADR 0041, #458).
 */
export function roomPerson(room: Room): { personId: string; name: string; initial: string } {
  return { personId: room.person?.id ?? room.id, name: fullName(room.person), initial: room.person?.initial ?? '' };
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
