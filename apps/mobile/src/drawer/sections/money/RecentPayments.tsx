import { StyleSheet, Text, View } from 'react-native';
import { amountOf } from '@/text/figures';
import { dayOf } from '@/time/calendar/dayOf';
import type { ReaderGender } from '@/session/useReaderGender';
import { ListRow } from '@/ui/drawer/listRow/ListRow';
import { RowGroup } from '@/ui/drawer/rowGroup/RowGroup';
import { colors, spacing, typography } from '@/ui/theme';
import { drawerTexts } from '../../drawerTexts';
import { recordId } from '../../records/recordSource';
import { moneyTexts } from './moneyTexts';
import type { DrawerMoney } from './MoneyContent';

const texts = moneyTexts.payments;

type Payment = DrawerMoney['recent_payments'][number];

type Props = {
  readonly payments: DrawerMoney['recent_payments'];
  readonly year: number;
  /** Rod čtenáře: „řekl jsi“ / „řekla jsi“. */
  readonly gender: ReaderGender;
  /** Ťuknutí na platbu jedné faktury; ID dokladu. Platba rozdělená na víc faktur se jen čte. */
  readonly onOpen: (invoiceId: string) => void;
};

/**
 * Naposledy zaplaceno (návrh 10c, 31b): poslední platné platby ze serveru od nejnovější, každá s odběratelem,
 * dnem, tím, odkud o ní Bára ví („řekl jsi“, „z banky“), a částkou. Bez plateb oddíl není.
 */
export function RecentPayments({ payments, year, gender, onOpen }: Props) {
  if (payments.length === 0) return null;

  return (
    <View style={styles.section}>
      <Text accessibilityRole="header" style={styles.heading}>
        {texts.title}
      </Text>
      <RowGroup>
        {payments.map((payment) => (
          <PaymentRow key={payment.payment} payment={payment} year={year} gender={gender} onOpen={onOpen} />
        ))}
      </RowGroup>
    </View>
  );
}

function PaymentRow({ payment, year, gender, onOpen }: { payment: Payment; year: number; gender: ReaderGender; onOpen: (invoiceId: string) => void }) {
  const names = [...new Set(payment.invoices.map(({ buyer, number }) => buyer ?? drawerTexts.documents.detail.invoice(number)))].join(', ');
  const [only, ...more] = payment.invoices;
  const opens = only !== undefined && more.length === 0;

  return (
    <ListRow
      title={names}
      subtitle={texts.line(dayOf(payment.paid_on, year), texts.source(payment.source, gender))}
      trailing={{ kind: 'value', text: texts.paid(amountOf(payment.amount, payment.currency)) }}
      {...(opens ? { onPress: () => onOpen(recordId(only.invoice)) } : {})}
    />
  );
}

const styles = StyleSheet.create({
  section: { gap: spacing.s },
  heading: { ...typography.sectionTitle, color: colors.text.ink },
});
