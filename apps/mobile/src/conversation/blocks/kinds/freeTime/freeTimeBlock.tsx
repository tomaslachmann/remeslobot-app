import { DateRow } from '../../../../ui/calendar/dateRow/DateRow';
import type { BlockModule } from '../../blockModule';
import { blockTexts } from '../../blockTexts';
import { calendarDay, clockOf, dateOf, shortDate, spokenDate, weekdayShort } from '../../calendar/calendarDates';

type Window = { readonly start: string; readonly end: string };

/** Okno časem; přes půlnoc i se dnem konce („16:00 – út 8:00“). */
function rangeOf({ start, end }: Window): string {
  return dateOf(end) === dateOf(start) ? `${clockOf(start)}–${clockOf(end)}` : `${clockOf(start)} – ${weekdayShort(calendarDay(dateOf(end)))} ${clockOf(end)}`;
}

/**
 * Volno (návrh 7f, „Kdy mám volno?“): volná okna po dnech. Co Bára v kalendáři nevidí
 * (soukromé obsazení, nepřítomnosti), řekne větou pod nadpisem: neznámé není volné.
 */
export const freeTimeBlock: BlockModule<'free_time'> = ({ from, to, windows, unknown }, { today }) => {
  const notes = [
    ...(windows.length === 0 ? [blockTexts.noWindows] : []),
    ...(unknown.length === 0 ? [] : [blockTexts.unknown(unknown.map((source) => blockTexts.unknownSources[source] ?? source))]),
  ];

  return {
    header: { icon: 'clock', title: `${shortDate(calendarDay(from))} – ${shortDate(calendarDay(to))}` },
    ...(notes.length === 0 ? {} : { text: { body: notes.join(' ') } }),
    ...(windows.length === 0
      ? {}
      : {
          rows: windows.map((window) => {
            const day = calendarDay(dateOf(window.start));

            return (
              <DateRow
                key={window.start}
                when={day.date === today ? 'today' : 'earlier'}
                tile={{ label: weekdayShort(day).toUpperCase(), number: String(day.day) }}
                spokenDate={spokenDate(day)}
                title={rangeOf(window)}
              />
            );
          }),
        }),
  };
};
