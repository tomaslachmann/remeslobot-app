import { StyleSheet, Text, View } from 'react-native';
import { ListRow } from '@/ui/drawer/listRow/ListRow';
import { RowGroup } from '@/ui/drawer/rowGroup/RowGroup';
import { Badge } from '@/ui/status/badge/Badge';
import type { BadgeKindName } from '@/ui/status/badge/badgeKinds';
import { Progress } from '@/ui/status/progress/Progress';
import { amountOf } from '@/text/figures';
import { calendarDay, dateOf, longDate } from '@/time/calendar/calendarDates';
import { colors, spacing, typography } from '@/ui/theme';
import { accountTexts as texts } from '../accountTexts';
import type { AccountOverview } from './useAccountOverview';

type Props = { overview: AccountOverview };

/** Stav firmy, jak ho ukáže odznak, a věta pod ním (`null` = bez věty). */
type AccountState = { readonly badge: BadgeKindName; readonly sentence: string | null };

/** Úsporný režim a proč; neznámý důvod (novější server) řekne jen, co dostane zákazník. */
const reduced = (reason: string | null): AccountState => ({ badge: 'accountReduced', sentence: (reason === null ? undefined : texts.reducedReasons[reason]) ?? texts.reducedUnknown });

/** Stav podle stropu útraty (`below`, `soft`, `hard`; neznámý stav z novějšího serveru je „běží“); tvrdý strop je úsporný režim z útraty i dřív, než ho firma zapíše. */
const running = (): AccountState => ({ badge: 'accountRunning', sentence: texts.states.running });
const bySpend: Readonly<Record<string, (reason: string | null) => AccountState>> = {
  below: running,
  soft: () => ({ badge: 'accountSaving', sentence: texts.states.saving }),
  hard: (reason) => reduced(reason ?? 'hard_cap'),
};

/** Stav firmy z přehledu: úsporný režim firmy má přednost a říká proč (důvod z API), jinak rozhodne strop útraty. */
const stateOf = ({ mode, mode_reason: reason, model_spend: { state } }: AccountOverview): AccountState =>
  mode === 'reduced' ? reduced(reason) : (bySpend[state] ?? running)(reason);

/**
 * Přehled účtu nahoře na obrazovce Účet (návrh 22a, #315): tarif a jeho stav, minuty tento měsíc
 * číslem a proužkem, strop doplatku jen ke čtení (mění se přes Báru), útrata za AI proti stropům
 * a řádek platby jen se zapnutými platbami (pilot ho nemá). Všechna čísla jsou z API, nic se nepočítá.
 */
export function AccountOverviewCard({ overview }: Props) {
  const { plan, minutes, overage_cap: overageCap, model_spend: spend, payment } = overview;
  const state = stateOf(overview);

  return (
    <RowGroup>
      <View style={styles.block}>
        <View style={styles.heading}>
          <Text accessibilityRole="header" style={styles.plan}>
            {texts.plans[plan] ?? texts.unknownPlan}
          </Text>
          <Badge kind={state.badge} />
        </View>
        {state.sentence === null ? null : <Text style={styles.note}>{state.sentence}</Text>}
      </View>
      <Meter title={texts.minutesTitle} value={texts.minutesValue(minutes.used, minutes.included)} spoken={texts.minutesSpoken(minutes.used, minutes.included)} done={minutes.used} total={minutes.included} />
      <ListRow title={texts.overageCapTitle} subtitle={texts.overageCapNote} trailing={{ kind: 'value', text: amountOf(overageCap) }} />
      {spend.spent === null ? (
        <ListRow title={texts.spendTitle} subtitle={texts.spendUnknown} />
      ) : (
        <Meter
          title={texts.spendTitle}
          value={texts.spendValue(spend.spent, spend.hard_cap)}
          spoken={texts.spendSpoken(spend.spent, spend.hard_cap)}
          done={spend.spent}
          total={spend.hard_cap}
          note={texts.spendCaps(spend.soft_cap, spend.hard_cap)}
        />
      )}
      {payment === null ? null : (
        <ListRow
          title={texts.paymentTitle}
          subtitle={[texts.paymentWithoutVat(payment.price_point, payment.currency), payment.trial_ends_at === null ? null : texts.trialEnds(longDate(calendarDay(dateOf(payment.trial_ends_at))))]
            .filter((part) => part !== null)
            .join(' · ')}
          trailing={{ kind: 'value', text: texts.paymentValue(payment.price_point_with_vat, payment.currency, texts.periods[payment.billing_period]) }}
        />
      )}
    </RowGroup>
  );
}

type MeterProps = { title: string; value: string; spoken: string; done: number; total: number; note?: string };

/**
 * Údaj s proužkem (minuty, útrata): název a hodnota na řádku, pod nimi proužek a případně věta.
 * Čtečka přečte název s hodnotou jako celek a proužek zvlášť s procenty.
 */
function Meter({ title, value, spoken, done, total, note }: MeterProps) {
  return (
    <View style={styles.block}>
      <View accessible accessibilityLabel={`${title}, ${spoken}`} style={styles.heading}>
        <Text style={styles.title}>{title}</Text>
        <Text style={styles.value}>{value}</Text>
      </View>
      <Progress kind="line" done={done} total={total} label={title} />
      {note === undefined ? null : <Text style={styles.note}>{note}</Text>}
    </View>
  );
}

const styles = StyleSheet.create({
  block: { gap: spacing.s, paddingHorizontal: spacing.l, paddingVertical: spacing.m },
  heading: { flexDirection: 'row', flexWrap: 'wrap', alignItems: 'center', justifyContent: 'space-between', gap: spacing.s },
  plan: { ...typography.cardTitle, color: colors.text.ink },
  title: { ...typography.calloutStrong, color: colors.text.ink },
  value: { ...typography.amount, color: colors.text.ink },
  note: { ...typography.footnote, color: colors.text.gray },
});
