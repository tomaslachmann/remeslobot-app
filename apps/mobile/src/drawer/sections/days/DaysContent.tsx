import { calendarDay, spokenDate } from '@/conversation/blocks/calendar/calendarDates';
import { dayTileOf } from '@/conversation/blocks/calendar/dayTile';
import { DayRow } from '@/ui/drawer/dayRow/DayRow';
import { RowGroup } from '@/ui/drawer/rowGroup/RowGroup';
import { drawerTexts } from '../../drawerTexts';
import { RecordList } from '../../records/list/RecordList';
import type { RecordsState } from '../../records/useRecords';
import type { DrawerDay } from '../../source/drawerSource';
import { useDrawer } from '../../source/useDrawer';
import type { DrawerSectionContentProps } from '../drawerSection';
import { useDays } from './useDays';

/**
 * Obsah přihrádky Dny (#290, návrh 11e): dny s věcmi od nejnovějšího, každý jedním řádkem ze
 * serveru („čtvrtek · 11 věcí“, dnešek „Dnes · 11 věcí“; věta dne zatím není, rozhodnutí zakladatele
 * k #287). Dnešek pozná podle dneška firmy ze vstupu do šuplíku, ne podle hodin telefonu.
 */
export function DaysContent({ companyId }: DrawerSectionContentProps) {
  const { drawer } = useDrawer(companyId);

  return <DaysList records={useDays(companyId)} today={drawer?.today ?? null} />;
}

type ListProps = {
  records: RecordsState<DrawerDay>;
  /** Dnešek firmy; `null`, dokud nepřišel, pak jsou všechny dny šedé. */
  today: string | null;
};

/** Seznam dnů nad daty odkudkoli (přihrádka, Storybook) v pořadí ze serveru, bez nadpisů týdnů. */
export function DaysList({ records, today }: ListProps) {
  return (
    <RecordList records={records} empty={drawerTexts.sections.days.empty} texts={drawerTexts.days}>
      {(days) => (
        <RowGroup>
          {days.map(({ date, line }) => {
            const day = calendarDay(date);
            const { when, tile } = dayTileOf(day, today);

            return <DayRow key={date} when={when} dayName={tile.label} dayNumber={tile.number} spokenDate={spokenDate(day)} title={line} />;
          })}
        </RowGroup>
      )}
    </RecordList>
  );
}
