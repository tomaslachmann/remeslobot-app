import type { BlockModule } from '@/conversation/blocks/blockModule';
import { blockTexts } from '@/conversation/blocks/blockTexts';
import { rangeTitle, spokenDays } from '@/conversation/blocks/calendar/calendarDates';
import { timeWindowRow } from '@/conversation/blocks/calendar/timeWindowRow';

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
      : { rows: windows.map((window) => timeWindowRow(window, today)) }),
  };
};
