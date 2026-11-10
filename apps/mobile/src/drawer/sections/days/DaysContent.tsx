import { useRouter } from 'expo-router';
import { calendarDay, spokenDate } from '@/conversation/blocks/calendar/calendarDates';
import { dayTileOf } from '@/conversation/blocks/calendar/dayTile';
import { DayRow } from '@/ui/drawer/dayRow/DayRow';
import { RowGroup } from '@/ui/drawer/rowGroup/RowGroup';
import { useLeaveOnce } from '@/ui/screen/useLeaveOnce';
import { drawerTexts } from '../../drawerTexts';
import { RecordList } from '../../records/list/RecordList';
import type { RecordsState } from '../../records/useRecords';
import type { DrawerDay } from '../../source/drawerSource';
import { useDrawer } from '../../source/useDrawer';
import type { DrawerSectionContentProps } from '../drawerSection';
import { dayHref } from './dayHref';
import { useDays } from './useDays';

/**
 * Obsah přihrádky Dny (#290, návrh 11e): dny s věcmi od nejnovějšího, každý jedním řádkem ze
 * serveru („čtvrtek · 11 věcí“, dnešek „Dnes · 11 věcí“; věta dne zatím není, rozhodnutí zakladatele
 * k #287). Ťuknutí na den otevře jeho detail, jen jednou. Dnešek pozná podle dneška firmy ze vstupu do šuplíku, ne podle hodin telefonu.
 */
export function DaysContent({ companyId }: DrawerSectionContentProps) {
  const { drawer } = useDrawer(companyId);
  const router = useRouter();
  const once = useLeaveOnce();

  return <DaysList records={useDays(companyId)} today={drawer?.today ?? null} onOpen={(date) => once(() => router.navigate(dayHref(companyId, date)))()} />;
}

type ListProps = {
  records: RecordsState<DrawerDay>;
  /** Dnešek firmy; `null`, dokud nepřišel, pak jsou všechny dny šedé. */
  today: string | null;
  /** Ťuknutí na den; bez něj řádek není tlačítko, jen se čte. */
  onOpen?: (date: string) => void;
};

/** Seznam dnů nad daty odkudkoli (přihrádka, Storybook) v pořadí ze serveru, bez nadpisů týdnů. */
export function DaysList({ records, today, onOpen }: ListProps) {
  return (
    <RecordList records={records} empty={drawerTexts.sections.days.empty} texts={drawerTexts.days}>
      {(days) => (
        <RowGroup>
          {days.map(({ date, line }) => {
            const day = calendarDay(date);
            const { when, tile } = dayTileOf(day, today);

            return <DayRow key={date} when={when} dayName={tile.label} dayNumber={tile.number} spokenDate={spokenDate(day)} title={line} onPress={onOpen && (() => onOpen(date))} />;
          })}
        </RowGroup>
      )}
    </RecordList>
  );
}
