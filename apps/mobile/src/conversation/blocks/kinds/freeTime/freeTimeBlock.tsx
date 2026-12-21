import type { BlockModule } from '@/conversation/blocks/blockModule';
import { blockTexts } from '@/conversation/blocks/blockTexts';
import { rangeTitle, spokenDays } from '@/time/calendar/calendarDates';
import { timeWindowRow } from '@/conversation/blocks/calendar/timeWindowRow';

/**
 * Volno (návrh 7f, „Kdy mám volno?“): volná okna po dnech s titulkem („Celý den“, „Od 11:00“)
 * a popiskem z termínů těch dnů (`appointments`, starší blok je nemá). Co Bára v kalendáři nevidí
 * (soukromé obsazení, nepřítomnosti), řekne větou pod nadpisem: neznámé není volné. Hlavička
 * s rozsahem a ikonou zůstává (rozhodnutí orchestrátora k #602).
 */
export const freeTimeBlock: BlockModule<'free_time'> = ({ from, to, windows, unknown, appointments = [] }, { today, openDetail }) => {
  const notes = [...(windows.length === 0 ? [blockTexts.noWindows] : []), ...(unknown.length === 0 ? [] : [blockTexts.unknown(unknown)])];

  return {
    header: { icon: 'clock', title: rangeTitle(from, to), spoken: spokenDays(from, to) },
    ...(notes.length === 0 ? {} : { text: { body: notes.join('. ') } }),
    ...(windows.length === 0 ? {} : { rows: windows.map((window) => timeWindowRow(window, appointments, today, openDetail)) }),
  };
};
