import { DateRow } from '@/ui/calendar/dateRow/DateRow';
import type { BlockContext, BlockSlots } from '@/conversation/blocks/blockModule';
import { blockTexts } from '@/conversation/blocks/blockTexts';
import { labelledHeadlineOf, spokenHeadlineOf, windowPress, type AppointmentPart } from '@/conversation/blocks/calendar/appointmentParts';
import { calendarDay, clockOf, clockSpan, dateOf, spokenDate, spokenRange } from '@/time/calendar/calendarDates';
import { dayTileOf } from '@/time/calendar/dayTile';

/** Časové okno volna v kalendáři, s tím, jakou část pracovního dne zabírá (`extent`, #602). */
type TimeWindow = BlockSlots<'free_time'>['windows'][number];

/**
 * Řádek okna (návrh 7f): dlaždice dne, titulek podle toho, jakou část dne okno zabírá („Celý den“,
 * „Od 11:00“, „Do 14:00“), a pod ním rozmezí, nebo co zbytek dne zabírá, z dat bez skloňování
 * („Kučerová 8:00 · návrh“). Čtečka přečte den slovy, titulek a totéž větou, klepnutí na řádek otevře detail okna (#606).
 */
export function timeWindowRow({ start, end, extent }: TimeWindow, appointments: readonly AppointmentPart[], today: string | null, openDetail: BlockContext['openDetail']) {
  const day = calendarDay(dateOf(start));
  const ofDay = appointments.filter((part) => dateOf(part.start) === day.date);
  const text = blockTexts.window(extent);
  const range = clockSpan(start, end);
  const title = text.title(clockOf(start), clockOf(end), range);
  const detail = text.detail(range, ofDay.length === 0 ? null : ofDay.map(labelledHeadlineOf).join(', '));
  const spokenDetail = text.detail(spokenRange(start, end), ofDay.length === 0 ? null : ofDay.map(spokenHeadlineOf).join(', '));
  const spoken = [spokenDate(day), title === range ? spokenRange(start, end) : title, spokenDetail].filter(Boolean).join(', ');

  return <DateRow key={start} {...dayTileOf(day, today)} spoken={spoken} title={title} detail={detail} {...windowPress(openDetail, { start, end })} />;
}
