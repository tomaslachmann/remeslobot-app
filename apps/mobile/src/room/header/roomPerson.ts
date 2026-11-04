import type { Room } from '../history/roomSource';
import { roomTexts } from '../roomTexts';

/**
 * Člověk místnosti pro hlavičku: ID pro barvu (bez člověka místnost), jméno a iniciála z API.
 * TODO(#458): celé jméno a „Bez jména“ jsou dočasné; cíl je krátké jméno („Horáková“, 17a)
 * a člověk bez jména ukázaný identifikátorem.
 */
export function roomPerson(room: Room): { personId: string; name: string; initial: string } {
  return { personId: room.person?.id ?? room.id, name: room.person?.name ?? roomTexts.unnamed, initial: room.person?.initial ?? '' };
}

/**
 * Řádka pod jménem (17a): celá místnost říká, kdo zprávy vidí, zúžená zakázku. Jméno zakázky
 * přichází z API (`jobs[].title`).
 */
export function roomContext(room: Room, jobId: string | null): string {
  const job = room.jobs.find((each) => each.id === jobId);

  return job === undefined ? roomTexts.everyone(roomPerson(room).name) : roomTexts.narrowed(job.title);
}
