import { personAvatar } from '@/people/avatar/personAvatar';
import { fullName, shortName } from '@/people/names/personNames';
import type { Room } from '@/room/history/roomSource';
import { roomTexts } from '@/room/roomTexts';
import type { Assistant } from '@/ui/identity/assistant/assistantIdentity';

/**
 * Člověk místnosti pro hlavičku: avatar ({@link personAvatar}) a celé jméno.
 */
export function roomPerson(room: Room): { personId: string; name: string; initial: string } {
  return { ...personAvatar(room.person, room.id), name: fullName(room.person) };
}

/**
 * Řádka pod jménem (17a): celá místnost říká krátkým jménem, kdo zprávy vidí (tvoje i parťákovy, tvar jména je z API, #457), zúžená zakázku.
 * Bez kanálu (`channels` prázdné) zprávy nikdo nevidí, ať je člověk jakýkoli (rozhodnutí manažera k #458). Jméno zakázky přichází z API (`jobs[].title`).
 * Kontakt, který zákazník uvedl sám (#804), jde za to s označením, že je neověřený: řemeslník se mu může ozvat.
 * Místo realizace zúžené zakázky na řádce není: je to tlačítko na mapu pod filtrem ({@link roomSite}).
 */
export function roomContext(room: Room, jobId: string | null, assistant: Assistant): string {
  const job = room.jobs.find((each) => each.id === jobId);
  const contacts = (room.person?.unverified_contacts ?? []).map(({ value }) => roomTexts.unverifiedContact(value));
  const line = job !== undefined
    ? roomTexts.narrowed(job.title)
    : room.channels.length === 0 ? roomTexts.nobody(shortName(room.person)) : roomTexts.everyone(shortName(room.person), assistant);

  return [line, ...contacts].join(' · ');
}

/**
 * Místo realizace zúžené zakázky (#867), neověřené s označením: popisek tlačítka a adresa, kterou ťuknutí otevře v mapě (#886).
 * Celá místnost a zakázka bez místa ho nemají.
 */
export function roomSite(room: Room, jobId: string | null): { label: string; address: string } | null {
  const site = room.jobs.find((each) => each.id === jobId)?.site;

  return site === undefined ? null : { label: roomTexts.site(site), address: site.address };
}
