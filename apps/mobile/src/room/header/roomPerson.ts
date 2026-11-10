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
 * Kontakt, který zákazník uvedl sám (#804), jde za to s označením, že je neověřený: řemeslník se mu může ozvat.
 * Zúžená zakázka říká i místo realizace (#867), neověřené s označením.
 * TODO(#886): ťuknutí na adresu otevře mapu; zatím je adresa součást textu řádky.
 */
export function roomContext(room: Room, jobId: string | null): string {
  const job = room.jobs.find((each) => each.id === jobId);
  const contacts = (room.person?.unverified_contacts ?? []).map(({ value }) => roomTexts.unverifiedContact(value));
  const line = job !== undefined
    ? roomTexts.narrowed(job.title)
    : room.channels.length === 0 ? roomTexts.nobody(shortName(room.person)) : roomTexts.everyone(shortName(room.person));

  const site = job?.site === undefined ? [] : [roomTexts.site(job.site)];

  return [line, ...site, ...contacts].join(' · ');
}
