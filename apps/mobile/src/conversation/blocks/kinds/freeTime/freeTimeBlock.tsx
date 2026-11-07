import { DateRow } from '../../../../ui/calendar/dateRow/DateRow';
import type { BlockModule } from '../../blockModule';
import { blockTexts } from '../../blockTexts';
import { calendarDay, clockOf, clockRange, dateOf, rangeTitle, spokenDate, spokenDays, spokenRange, weekdayShort } from '../../calendar/calendarDates';
import { dayTileOf } from '../../calendar/dayTile';

type Window = { readonly start: string; readonly end: string };

/** Okno časem; přes půlnoc i se dnem konce („16:00 – út 8:00“). */
function rangeOf({ start, end }: Window): string {
  return dateOf(end) === dateOf(start) ? clockRange(start, end) : `${clockOf(start)} – ${weekdayShort(calendarDay(dateOf(end)))} ${clockOf(end)}`;
}

/**
 * Volno (návrh 7f, „Kdy mám volno?“): volná okna po dnech. Co Bára v kalendáři nevidí
 * (soukromé obsazení, nepřítomnosti), řekne větou pod nadpisem: neznámé není volné.
 * TODO(#602): titulek a popisek okna („Celý den“, „Od 11:00“, „ráno je navržená Kučerová“).
 * TODO(#602): hlavičku s rozsahem a ikonou návrh nemá; rozhodnout, jestli zůstane.
 */
export const freeTimeBlock: BlockModule<'free_time'> = ({ from, to, windows, unknown }, { today }) => {
  const notes = [...(windows.length === 0 ? [blockTexts.noWindows] : []), ...(unknown.length === 0 ? [] : [blockTexts.unknown(unknown)])];

  return {
    header: { icon: 'clock', title: rangeTitle(from, to), spoken: spokenDays(from, to) },
    ...(notes.length === 0 ? {} : { text: { body: notes.join('. ') } }),
    ...(windows.length === 0
      ? {}
      : {
          rows: windows.map((window) => {
            const day = calendarDay(dateOf(window.start));

            return <DateRow key={window.start} {...dayTileOf(day, today)} spoken={`${spokenDate(day)}, ${spokenRange(window.start, window.end)}`} title={rangeOf(window)} />;
          }),
        }),
  };
};
