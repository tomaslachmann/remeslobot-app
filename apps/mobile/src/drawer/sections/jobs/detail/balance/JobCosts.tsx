import { StyleSheet, Text } from 'react-native';
import { RowGroup } from '@/ui/drawer/rowGroup/RowGroup';
import { ListRow } from '@/ui/drawer/listRow/ListRow';
import { colors, typography } from '@/ui/theme';
import { RecordList } from '../../../../records/list/RecordList';
import type { RecordFilters, RecordRow } from '../../../../records/recordSource';
import { useRecords, type RecordsState } from '../../../../records/useRecords';
import { workBalanceTexts } from './workBalanceTexts';

const texts = workBalanceTexts.list;

/** Náklady zakázky z výpisu druhu `costs` (`filters[job_id]`), od nejnovějšího; čte je jen vlastník. */
export const useJobCosts = (companyId: string, jobId: string): RecordsState => useRecords(companyId, 'costs', { 'filters[job_id]': jobId } satisfies RecordFilters);

/** Stav nákladu slovem vpravo; hotový náklad (s dokladem a jistou částkou) žádné slovo nemá. */
const stateOf = (row: RecordRow) => (row.status === null ? undefined : texts.state[row.status]);

/**
 * Náklady zakázky pod dlaždicí (#1548): název, pod ním věta ze serveru (zakázka, částka, doklad) a vpravo slovo
 * „Bez dokladu“ nebo „K upřesnění“. Zakázka bez nákladů oddíl nemá (dlaždice to řekne sama); nenačtený výpis
 * ukáže stav čtení.
 */
export function JobCosts({ costs }: { costs: RecordsState }) {
  if (costs.rows !== null && costs.rows.length === 0) return null;

  return (
    <>
      <Text accessibilityRole="header" style={styles.heading}>
        {texts.title}
      </Text>
      <RecordList records={costs} empty={{ title: texts.title, message: '' }} texts={texts}>
        {(rows) => (
          <RowGroup>
            {rows.map((row) => {
              const state = stateOf(row);

              return <ListRow key={row.address} title={row.title} {...(row.subtitle === null ? {} : { subtitle: row.subtitle })} {...(state === undefined ? {} : { trailing: { kind: 'value' as const, text: state } })} />;
            })}
          </RowGroup>
        )}
      </RecordList>
    </>
  );
}

const styles = StyleSheet.create({ heading: { ...typography.sectionTitle, color: colors.text.ink } });
