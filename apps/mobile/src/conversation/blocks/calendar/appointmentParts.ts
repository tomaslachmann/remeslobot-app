import type { components } from '@remeslobot/contracts';
import { shortName } from '../../../people/names/personNames';
import { slotLooks, type SlotLookName } from '../../../ui/calendar/slotLook/slotLooks';
import { blockTexts } from '../blockTexts';
import { clockOf, dateOf, minuteOf } from './calendarDates';

/** Část termínu v bloku kalendáře nebo návštěv; tvar je jeden pro všechny bloky (`ScheduleSlots`). */
export type AppointmentPart = components['schemas']['ScheduleDayBlock']['slots']['appointments'][number];

/** Stav termínu a vzhled v kalendáři: domluvený plný, čekající na kohokoli obrys návrhu. */
const stateLooks: Record<string, SlotLookName> = { agreed: 'agreed', awaiting_tradesman: 'proposed', awaiting_customer: 'proposed' };

const DAY_MINUTES = 24 * 60;

/**
 * Kdo termín má: krátké jméno z bloku, bez něj celé jméno (#484, #531). Nic se tu neodvozuje,
 * obojí dodává server jako data ({@link shortName}).
 */
export const customerOf = (part: AppointmentPart) => shortName({ name: part.customer, short_name: part.customer_short ?? null, identifier: null });

/** Jak termín vypadá v kalendáři; neznámý stav jako návrh, ať nevypadá domluveně. */
export const lookOf = (part: AppointmentPart): SlotLookName => stateLooks[part.state] ?? 'proposed';

/** Co se dělá: zakázka a druh termínu („Pokládka vinylu · zaměření“). */
export const workOf = (part: AppointmentPart) => [part.job, blockTexts.kinds[part.kind]].filter(Boolean).join(' · ');

/** Zákazník a začátek, jak je návrh píše do přehledu („Horáková 13:00“). */
export const headlineOf = (part: AppointmentPart) => `${customerOf(part)} ${clockOf(part.start)}`;

/** Zákazník a začátek se slovem stavu, když ho termín má („Horáková 13:00 · návrh“). */
export const labelledHeadlineOf = (part: AppointmentPart) => [headlineOf(part), slotLooks[lookOf(part)].note].filter(Boolean).join(' · ');

/** Minuta dne, kdy část začíná a končí; část do půlnoci končí koncem dne, ne v 0:00. */
export function minutesOf(part: AppointmentPart): { readonly start: number; readonly end: number } {
  return { start: minuteOf(part.start), end: dateOf(part.end) > dateOf(part.start) ? DAY_MINUTES : minuteOf(part.end) };
}
