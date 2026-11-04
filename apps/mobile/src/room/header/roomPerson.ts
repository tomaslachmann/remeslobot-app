import type { Room } from '../history/roomSource';

/** Člověk bez jména (skryté číslo, nikdo ho nepojmenoval): volba agenta k #183. */
export const unnamed = 'Bez jména';

/** Člověk místnosti pro hlavičku: ID pro barvu (bez člověka místnost), jméno a iniciály. */
export function roomPerson(room: Room): { personId: string; name: string; initials: string } {
  const name = room.person?.name ?? unnamed;

  return { personId: room.person?.id ?? room.id, name, initials: initialsOf(name) };
}

/**
 * Iniciály z prvního a posledního slova jména („Jana Horáková“ → „JH“, „Dvořák“ → „D“). Volba
 * agenta k #183: API iniciály nedává a návrh je kreslí různě (17a „H“, Identita „JH“).
 */
function initialsOf(name: string): string {
  const words = name.split(' ').filter((word) => word !== '');
  const first = words[0] ?? '';
  const last = words.length > 1 ? (words.at(-1) ?? '') : '';

  return [first, last].map((word) => Array.from(word)[0] ?? '').join('').toLocaleUpperCase('cs');
}

/**
 * Řádka pod jménem (17a): celá místnost říká, kdo zprávy vidí, zúžená zakázku. Volba se jménem
 * zakázky přichází z API (`jobs[].title`).
 */
export function roomContext(room: Room, jobId: string | null): string {
  const job = room.jobs.find((each) => each.id === jobId);

  return job === undefined ? `Místnost · ${roomPerson(room).name} vidí tvoje i Bářiny zprávy` : `Místnost · zúženo na ${job.title}`;
}
