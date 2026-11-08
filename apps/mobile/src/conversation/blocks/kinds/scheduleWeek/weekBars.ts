import type { WeekBar } from '@/ui/calendar/week/WeekGrid';
import { lookOf, minutesOf, type AppointmentPart } from '@/conversation/blocks/calendar/appointmentParts';

/** Sloupec týdne bez termínů ukazuje pracovní den 7:00 až 17:00 (návrh 7f). */
const defaultHours = { start: 7 * 60, end: 17 * 60 } as const;

/** Nejnižší pruh, aby byl i krátký termín vidět (podíl výšky sloupce). */
const minimumHeight = 0.08;

const HOUR = 60;

/**
 * Pruhy termínů ve sloupcích týdne: všechny sloupce mají stejné rozpětí hodin, od celé hodiny
 * před prvním začátkem do celé hodiny po posledním konci v týdnu, aspoň pracovní den.
 */
export function weekBars(parts: readonly AppointmentPart[]): (part: AppointmentPart) => WeekBar {
  const minutes = parts.map(minutesOf);
  const start = Math.floor(Math.min(defaultHours.start, ...minutes.map((each) => each.start)) / HOUR) * HOUR;
  const end = Math.ceil(Math.max(defaultHours.end, ...minutes.map((each) => each.end)) / HOUR) * HOUR;
  const span = end - start;

  return (part) => {
    const { start: from, end: to } = minutesOf(part);
    const height = Math.max((to - from) / span, minimumHeight);

    return { key: `${part.appointment_id}:${part.start}`, top: Math.min((from - start) / span, 1 - height), height, look: lookOf(part) };
  };
}
