import type { components } from '@remeslobot/contracts';
import { calendarDetailTexts } from '@/calendar/detail/calendarDetailTexts';
import { shortName } from '@/people/names/personNames';
import { slotLooks, type SlotLookName } from '@/ui/calendar/slotLook/slotLooks';
import { blockTexts } from '@/conversation/blocks/blockTexts';
import type { BlockContext } from '@/conversation/blocks/blockModule';
import { clockOf, dateOf, minuteOf, spokenDate, spokenRange, type CalendarDay } from '@/time/calendar/calendarDates';

/** Část termínu v bloku kalendáře nebo návštěv; tvar je jeden pro všechny bloky (`ScheduleSlots`). */
export type AppointmentPart = components['schemas']['ScheduleDayBlock']['slots']['appointments'][number];

/** Stav termínu a vzhled v kalendáři: domluvený plný, čekající na kohokoli obrys návrhu. */
const stateLooks = new Map<AppointmentPart['state'], SlotLookName>([
  ['agreed', 'agreed'],
  ['awaiting_tradesman', 'proposed'],
  ['awaiting_customer', 'proposed'],
]);

const DAY_MINUTES = 24 * 60;

/**
 * Kdo termín má: krátké jméno z bloku, bez něj celé jméno (#484, #531). Nic se tu neodvozuje,
 * obojí dodává server jako data ({@link shortName}).
 */
export const customerOf = ({ customer, customer_short }: Pick<AppointmentPart, 'customer' | 'customer_short'>) =>
  shortName({ name: customer, short_name: customer_short ?? null, identifier: null });

/** Jak termín vypadá v kalendáři; neznámý stav jako návrh, ať nevypadá domluveně. */
export const lookOf = (part: AppointmentPart): SlotLookName => stateLooks.get(part.state) ?? 'proposed';

/** Co se dělá: zakázka a druh termínu („Pokládka vinylu · zaměření“). */
export const workOf = (part: AppointmentPart) => [part.job, blockTexts.kinds[part.kind]].filter(Boolean).join(' · ');

/** Co se dělá, jak to řekne čtečka („Pokládka vinylu, zaměření“). */
export const spokenWorkOf = (part: AppointmentPart) => [part.job, blockTexts.kinds[part.kind]].filter(Boolean).join(', ');

/** Zákazník a začátek, jak je návrh píše do přehledu („Horáková 13:00“). */
export const headlineOf = (part: AppointmentPart) => `${customerOf(part)} ${clockOf(part.start)}`;

/** Zákazník a začátek se slovem stavu, když ho termín má („Horáková 13:00 · návrh“). */
export const labelledHeadlineOf = (part: AppointmentPart) => [headlineOf(part), slotLooks[lookOf(part)].note].filter(Boolean).join(' · ');

/** Termín, jak ho řekne čtečka v přehledu („Horáková od 13:00 do 14:00, návrh“). */
export const spokenHeadlineOf = (part: AppointmentPart) => [`${customerOf(part)} ${spokenRange(part.start, part.end)}`, slotLooks[lookOf(part)].note].filter(Boolean).join(', ');

/** Minuta dne, kdy část začíná a končí; část do půlnoci končí koncem dne, ne v 0:00. */
export function minutesOf(part: AppointmentPart): { readonly start: number; readonly end: number } {
  return { start: minuteOf(part.start), end: dateOf(part.end) > dateOf(part.start) ? DAY_MINUTES : minuteOf(part.end) };
}

/** Ťuknutí na řádek, který otevře detail (#606): vlastnosti `onPress` a `hint` pro řádek; bez `openDetail` (Storybook) nic, řádek se jen čte. */
type Press = { readonly onPress?: () => void; readonly hint?: string };

/** Ťuknutí na termín otevře jeho detail. */
export const appointmentPress = (openDetail: BlockContext['openDetail'], part: Pick<AppointmentPart, 'appointment_id'>): Press =>
  openDetail === undefined ? {} : { onPress: () => openDetail({ kind: 'appointment', id: part.appointment_id }), hint: calendarDetailTexts.hints.appointment };

/**
 * Ťuknutí na den v týdnu nebo měsíci (#606): den s jedním termínem otevře rovnou jeho detail, den s víc termíny
 * řekne Báře, ať den ukáže (denní blok, každý termín v něm se otevře sám); den bez termínů nic.
 */
export const dayPress = (context: Pick<BlockContext, 'openDetail' | 'sendText'>, day: CalendarDay, parts: readonly AppointmentPart[]): Press => {
  const [only, second] = parts;

  if (context.openDetail === undefined || only === undefined) return {};
  if (second === undefined) return appointmentPress(context.openDetail, only);

  return { onPress: () => void context.sendText(calendarDetailTexts.askDay(spokenDate(day))), hint: calendarDetailTexts.hints.day };
};

/** Ťuknutí na volné okno otevře jeho detail. */
export const windowPress = (openDetail: BlockContext['openDetail'], window: { readonly start: string; readonly end: string }): Press =>
  openDetail === undefined ? {} : { onPress: () => openDetail({ kind: 'window', starts_at: window.start, ends_at: window.end }), hint: calendarDetailTexts.hints.window };
