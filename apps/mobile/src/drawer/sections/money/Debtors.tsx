import { StyleSheet, Text, View } from 'react-native';
import { amountOf } from '@/text/figures';
import { dayOf } from '@/time/calendar/dayOf';
import { ListRow } from '@/ui/drawer/listRow/ListRow';
import { RowGroup } from '@/ui/drawer/rowGroup/RowGroup';
import { Avatar } from '@/ui/identity/avatar/Avatar';
import { colors, spacing, typography } from '@/ui/theme';
import { drawerTexts } from '../../drawerTexts';
import { recordId } from '../../records/recordSource';
import { billingTrailing } from '../documents/record/invoiceRecordKind';
import { moneyTexts } from './moneyTexts';
import type { DrawerMoney } from './MoneyContent';

const texts = moneyTexts.debtors;

type Debtor = DrawerMoney['debtors'][number];

type Props = {
  readonly debtors: DrawerMoney['debtors'];
  readonly currency: string;
  /** Rok „teď“: dny z jiného roku nesou rok. */
  readonly year: number;
  /** Ťuknutí na faktury, která dluží; ID dokladu. */
  readonly onOpen: (invoiceId: string) => void;
};

/**
 * Kdo dluží (návrh 10c, příběh 136): otevřené faktury ze serveru v jeho pořadí (po splatnosti napřed), každá
 * jedním řádkem se zbývající částkou, splatností nebo dny po ní a připomínkami, které odešly. Ťuknutí otevře
 * doklad. Když nikdo nedluží, Bára to řekne větou.
 */
export function Debtors({ debtors, currency, year, onOpen }: Props) {
  return (
    <View style={styles.section}>
      <Text accessibilityRole="header" style={styles.heading}>
        {texts.title}
      </Text>
      {debtors.length === 0 ? (
        <Text style={styles.none}>{texts.none}</Text>
      ) : (
        <RowGroup>
          {debtors.map((debtor) => (
            <DebtorRow key={debtor.invoice} debtor={debtor} currency={currency} year={year} onOpen={() => onOpen(recordId(debtor.invoice))} />
          ))}
        </RowGroup>
      )}
    </View>
  );
}

function DebtorRow({ debtor, currency, year, onOpen }: { debtor: Debtor; currency: string; year: number; onOpen: () => void }) {
  const name = debtor.buyer ?? drawerTexts.documents.detail.invoice(debtor.number);
  const trailing = billingTrailing(debtor.billing_state);
  const due = debtor.days_overdue === null ? texts.dueOn(dayOf(debtor.due_date, year)) : texts.daysOverdue(debtor.days_overdue);
  const subtitle = [
    due,
    debtor.outstanding < debtor.payable ? texts.ofTotal(amountOf(debtor.payable, currency)) : null,
    debtor.reminders_sent > 0 ? texts.reminders(debtor.reminders_sent, debtor.last_reminder_on === null ? null : dayOf(debtor.last_reminder_on, year)) : null,
  ]
    .filter((part) => part !== null)
    .join(', ');

  return (
    <ListRow
      leading={<Avatar kind="person" personId={recordId(debtor.customer)} name={name} initials="" size="small" />}
      title={`${name} · ${amountOf(debtor.outstanding, currency)}`}
      subtitle={subtitle}
      {...(trailing === undefined ? {} : { trailing })}
      onPress={onOpen}
    />
  );
}

const styles = StyleSheet.create({
  section: { gap: spacing.s },
  heading: { ...typography.sectionTitle, color: colors.text.ink },
  none: { ...typography.remark, color: colors.text.inkSoft },
});
