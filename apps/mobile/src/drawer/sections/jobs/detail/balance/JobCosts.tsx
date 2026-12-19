import { StyleSheet, Text } from 'react-native';
import { amountOf } from '@/text/figures';
import { RowGroup } from '@/ui/drawer/rowGroup/RowGroup';
import { ListRow } from '@/ui/drawer/listRow/ListRow';
import { colors, typography } from '@/ui/theme';
import { RecordList } from '../../../../records/list/RecordList';
import type { RecordFilters, RecordRow } from '../../../../records/recordSource';
import { useRecords, type RecordsState } from '../../../../records/useRecords';
import { workBalanceTexts } from './workBalanceTexts';

const texts = workBalanceTexts.list;

/** Náklady zakázky z výpisu druhu `costs` (`filters[job_id]`), od nejnovějšího; čte je jen vlastník. */
const useJobCosts = (companyId: string, jobId: string): RecordsState => useRecords(companyId, 'costs', { 'filters[job_id]': jobId } satisfies RecordFilters);

/** Stav nákladu slovem pod názvem; hotový náklad (s dokladem a jistou částkou) žádné slovo nemá. */
const stateOf = (row: RecordRow) => (row.status === null ? undefined : texts.state[row.status]);

/** Částka nákladu vpravo z `cost` (haléře ze serveru); nejasná částka řekne slovy, že je k upřesnění. */
const amountOfCost = ({ cost }: RecordRow) => (cost === undefined ? undefined : cost.total_hellers === null ? texts.unclearAmount : amountOf(cost.total_hellers, cost.currency ?? undefined));

/**
 * Náklady zakázky `jobId` pod dlaždicí. Výpis se čte až tady, takže zakázka bez `work_balance` (kdo náklady nevidí)
 * ho nepožaduje: detail tenhle oddíl vykreslí jen u vlastníka.
 */
export function JobCosts({ companyId, jobId }: { companyId: string; jobId: string }) {
  return <CostsList costs={useJobCosts(companyId, jobId)} />;
}

/**
 * Náklady zakázky pod dlaždicí (#1548): název, pod ním slovo „Bez dokladu“ nebo „K upřesnění“ (hotový náklad
 * žádné nemá) a vpravo částka ze serveru. Zakázka bez nákladů oddíl nemá (dlaždice to řekne sama); nenačtený
 * výpis ukáže stav čtení.
 */
export function CostsList({ costs }: { costs: RecordsState }) {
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
              const amount = amountOfCost(row);

              return (
                <ListRow
                  key={row.address}
                  title={row.title}
                  {...(state === undefined ? {} : { subtitle: state })}
                  {...(amount === undefined ? {} : { trailing: { kind: 'value' as const, text: amount } })}
                />
              );
            })}
          </RowGroup>
        )}
      </RecordList>
    </>
  );
}

const styles = StyleSheet.create({ heading: { ...typography.sectionTitle, color: colors.text.ink } });
