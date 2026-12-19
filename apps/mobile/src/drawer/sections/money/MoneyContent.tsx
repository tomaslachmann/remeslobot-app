import type { components } from '@remeslobot/contracts';
import { useRouter } from 'expo-router';
import { StyleSheet, View } from 'react-native';
import { answer } from '@/api/answer';
import { useServices } from '@/services/ServicesContext';
import { useReaderGender, type ReaderGender } from '@/session/useReaderGender';
import { EmptyState } from '@/ui/drawer/emptyState/EmptyState';
import { useLeaveOnce } from '@/ui/screen/useLeaveOnce';
import { spacing } from '@/ui/theme';
import { drawerTexts } from '../../drawerTexts';
import { ReadStatus } from '../../status/DrawerStatus';
import { useDrawerRead, type DrawerRead } from '../../source/useDrawerRead';
import type { DrawerSectionContentProps } from '../drawerSection';
import { documentHref } from '../documents/record/invoiceRecordKind';
import { withOrigin } from '../../records/row/recordOrigin';
import { Debtors } from './Debtors';
import { MonthSummary } from './MonthSummary';
import { moneyTexts } from './moneyTexts';
import { RecentPayments } from './RecentPayments';

/** Přihrádka Peníze z `GET …/drawer/money` (#293): souhrn měsíce, kdo dluží, naposledy zaplaceno; částky v haléřích s DPH. */
export type DrawerMoney = components['schemas']['DrawerMoneyResource'];

/** Peníze firmy `companyId` v cache šuplíku jako ostatní čtení; co zneplatní šuplík, zneplatní i je. */
function useMoney(companyId: string): DrawerRead<DrawerMoney> {
  const { api } = useServices();

  return useDrawerRead(companyId, ['money'], () => answer(api.GET('/companies/{company}/drawer/money', { params: { path: { company: companyId } } })));
}

/**
 * Obsah přihrádky Peníze (#1526, návrh 10c, příběh 136): souhrn měsíce, kdo dluží a naposledy zaplaceno z jednoho
 * čtení serveru. Aplikace nic nepočítá ani nepřeskládává. Ťuknutí na dlužnou fakturu nebo platbu jedné faktury
 * otevře doklad, jen jednou, druhé ťuknutí už nic nepošle. Přihrádka bez jediné faktury a platby řekne prázdným stavem,
 * jak se naplní.
 */
export function MoneyContent({ companyId }: DrawerSectionContentProps) {
  const router = useRouter();
  const once = useLeaveOnce();
  const open = (invoiceId: string) => once(() => router.navigate(withOrigin(documentHref(companyId, invoiceId), 'money')))();

  return <MoneyView read={useMoney(companyId)} gender={useReaderGender()} now={new Date()} onOpen={open} />;
}

type ViewProps = {
  readonly read: DrawerRead<DrawerMoney>;
  readonly gender: ReaderGender;
  /** Kdy se přihrádka otevřela: dny z jiného roku nesou rok. */
  readonly now: Date;
  /** Otevře doklad podle jeho ID. */
  readonly onOpen: (invoiceId: string) => void;
};

/** Peníze nad daty odkudkoli (přihrádka, Storybook): stav čtení a pod ním oddíly, když je co ukázat. */
export function MoneyView({ read: { data, loading, failure, retry }, gender, now, onOpen }: ViewProps) {
  const year = now.getFullYear();

  return (
    <View style={styles.content}>
      <ReadStatus loaded={data !== null} loading={loading} failure={failure} retry={retry} loadingLabel={moneyTexts.loading} />
      {data === null ? null : isBlank(data) ? (
        <EmptyState {...drawerTexts.sections.money.empty} />
      ) : (
        <>
          <MonthSummary month={data.month} />
          <Debtors debtors={data.debtors} currency={data.month.currency} year={year} onOpen={onOpen} />
          <RecentPayments payments={data.recent_payments} year={year} gender={gender} onOpen={onOpen} />
        </>
      )}
    </View>
  );
}

/** Ještě nic nevystaveno, nezaplaceno ani nenakoupeno: ukáže se prázdný stav místo nul. */
const isBlank = ({ month, debtors, recent_payments }: DrawerMoney) => month.invoices_count === 0 && month.paid === 0 && month.costs.count === 0 && debtors.length === 0 && recent_payments.length === 0;

const styles = StyleSheet.create({ content: { gap: spacing.xl } });
