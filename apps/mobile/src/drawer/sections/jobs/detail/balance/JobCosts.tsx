import { StyleSheet, Text } from 'react-native';
import { amountOf } from '@/text/figures';
import { RowGroup } from '@/ui/drawer/rowGroup/RowGroup';
import { ListRow } from '@/ui/drawer/listRow/ListRow';
import { colors, typography } from '@/ui/theme';
import { RecordList } from '../../../../records/list/RecordList';
import type { RecordFilters, RecordRow } from '../../../../records/recordSource';
import { useRecords, type RecordsState } from '../../../../records/useRecords';
import { ReceiptRow } from './receipt/ReceiptRow';
import { workBalanceTexts } from './workBalanceTexts';

const texts = workBalanceTexts.list;

/** Náklady zakázky z výpisu druhu `costs` (`filters[job_id]`), od nejnovějšího; čte je jen vlastník. */
const useJobCosts = (companyId: string, jobId: string): RecordsState => useRecords(companyId, 'costs', { 'filters[job_id]': jobId } satisfies RecordFilters);

/** Slova pod názvem: stav nákladu (hotový žádný nemá) a že se do rozdílu nezapočítal (jiná měna); čtečka je přečte s názvem. */
function wordsOf({ status, cost }: RecordRow): string | undefined {
  const state = status === null ? undefined : texts.state[status];
  const outside = cost !== undefined && cost.total_hellers !== null && cost.work_balance_hellers === null ? texts.outsideBalance : undefined;
  const words = [state, outside].filter((word) => word !== undefined);

  return words.length === 0 ? undefined : words.join(', ');
}

/**
 * Částka vpravo z `cost`: ta, kterou náklad vstupuje do „zbývá na práci“ (základ jako v dlaždici, počítá server);
 * náklad mimo výpočet (jiná měna) ukáže svou částku, nejasná částka řekne slovy, že je k upřesnění.
 */
function amountOfCost({ cost }: RecordRow): string | undefined {
  if (cost === undefined) return undefined;
  if (cost.work_balance_hellers !== null) return amountOf(cost.work_balance_hellers);

  return cost.total_hellers === null ? texts.unclearAmount : amountOf(cost.total_hellers, cost.currency ?? undefined);
}

/**
 * Náklady zakázky `jobId` pod dlaždicí. Výpis se čte až tady, takže zakázka bez `work_balance` (kdo náklady nevidí)
 * ho nepožaduje: detail tenhle oddíl vykreslí jen u vlastníka.
 */
export function JobCosts({ companyId, jobId }: { companyId: string; jobId: string }) {
  return <CostsList companyId={companyId} costs={useJobCosts(companyId, jobId)} />;
}

/**
 * Náklady zakázky pod dlaždicí (#1548): název, pod ním slovo „Bez dokladu“ nebo „K upřesnění“ (hotový náklad
 * žádné nemá) a vpravo částka ze serveru. Náklad s fotkou účtenky má miniaturu a ťuknutí ji otevře ({@link ReceiptRow}). Zakázka bez nákladů oddíl nemá (dlaždice to řekne sama); nenačtený
 * výpis ukáže stav čtení.
 */
export function CostsList({ companyId, costs }: { companyId: string; costs: RecordsState }) {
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
              const words = wordsOf(row);
              const amount = amountOfCost(row);

              const content = {
                title: row.title,
                ...(words === undefined ? {} : { subtitle: words }),
                ...(amount === undefined ? {} : { trailing: { kind: 'value' as const, text: amount } }),
              };
              const receipt = row.cost?.receipt_file_id ?? null;

              return receipt === null ? <ListRow key={row.address} {...content} /> : <ReceiptRow key={row.address} companyId={companyId} fileId={receipt} {...content} />;
            })}
          </RowGroup>
        )}
      </RecordList>
    </>
  );
}

const styles = StyleSheet.create({ heading: { ...typography.sectionTitle, color: colors.text.ink } });
