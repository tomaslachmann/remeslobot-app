import { Fragment } from 'react';
import { StyleSheet, Text } from 'react-native';
import { RowGroup } from '@/ui/drawer/rowGroup/RowGroup';
import { useLeaveOnce } from '@/ui/screen/useLeaveOnce';
import { colors, typography } from '@/ui/theme';
import { drawerTexts } from '../../drawerTexts';
import { RecordList } from '../../records/list/RecordList';
import type { RecordRow } from '../../records/recordSource';
import { RecordListRow } from '../../records/row/RecordListRow';
import { useOpenRecord } from '../../records/row/useOpenRecord';
import type { RecordsState } from '../../records/useRecords';
import type { DrawerSectionContentProps } from '../drawerSection';
import { PEOPLE_CUSTOMERS, PEOPLE_OTHERS, peopleViews } from './views/peopleViews';

const texts = drawerTexts.people;

/** Obsah přihrádky Lidé (#288, návrh 11a): zákazníci, nebo ostatní podle přepínače, abecedně. */
export function PeopleContent({ companyId, view }: DrawerSectionContentProps) {
  const openPerson = useOpenRecord(companyId, useLeaveOnce());
  const others = view === PEOPLE_OTHERS;
  const records = peopleViews.useRecords(companyId, others ? PEOPLE_OTHERS : PEOPLE_CUSTOMERS);

  return <PeopleList records={records} empty={others ? texts.emptyOthers : drawerTexts.sections.people.empty} onOpen={openPerson} />;
}

type ListProps = {
  records: RecordsState;
  /** Co Bára řekne, když v pohledu nikdo není. */
  empty: { readonly title: string; readonly message: string };
  /** Ťuknutí na řádek člověka, který má detail. */
  onOpen: (row: RecordRow) => void;
};

/**
 * Seznam lidí nad daty odkudkoli (přihrádka, Storybook) v pořadí ze serveru, pod písmeny jako
 * v návrhu 11a. Písmeno je iniciála od modelu, aplikace ho ze jména neodvozuje: skupinu tvoří
 * sousední lidé se stejnou iniciálou a člověk bez ní písmeno nad sebou nemá. Písmeno čtečka
 * ohlásí jako nadpis. Řádek s avatarem dává druh záznamu z registru (`RecordListRow`).
 */
export function PeopleList({ records, empty, onOpen }: ListProps) {
  return (
    <RecordList records={records} empty={empty} texts={texts}>
      {(rows) =>
        lettersOf(rows).map(({ letter, people }) => (
          <Fragment key={people[0]?.address}>
            {letter === null ? null : (
              <Text accessibilityRole="header" style={styles.letter}>
                {letter}
              </Text>
            )}
            <RowGroup>
              {people.map((row) => (
                <RecordListRow key={row.address} row={row} onOpen={onOpen} />
              ))}
            </RowGroup>
          </Fragment>
        ))
      }
    </RecordList>
  );
}

/** Sousední lidé se stejnou iniciálou (i bez ní) v jedné skupině, v pořadí ze serveru. */
function lettersOf(rows: readonly RecordRow[]): { letter: string | null; people: RecordRow[] }[] {
  const groups: { letter: string | null; people: RecordRow[] }[] = [];

  for (const row of rows) {
    const last = groups[groups.length - 1];
    if (last !== undefined && last.letter === row.initial) last.people.push(row);
    else groups.push({ letter: row.initial, people: [row] });
  }

  return groups;
}

const styles = StyleSheet.create({
  letter: { ...typography.caption, color: colors.text.gray },
});
