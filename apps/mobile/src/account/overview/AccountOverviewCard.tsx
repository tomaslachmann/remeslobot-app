import { StyleSheet, Text, View } from 'react-native';
import { ListRow } from '@/ui/drawer/listRow/ListRow';
import { RowGroup } from '@/ui/drawer/rowGroup/RowGroup';
import { Badge } from '@/ui/status/badge/Badge';
import type { BadgeKindName } from '@/ui/status/badge/badgeKinds';
import { amountOf } from '@/text/figures';
import { calendarDay, dateOf, longDate } from '@/time/calendar/calendarDates';
import { colors, spacing, typography } from '@/ui/theme';
import { accountTexts as texts } from '../accountTexts';
import type { AccountOverview } from './useAccountOverview';
import { forAssistant, useAssistant, type ByAssistant } from '@/ui/identity/assistant/assistantIdentity';

type Props = { overview: AccountOverview };

/** Stav firmy, jak ho ukáže odznak, a věta pod ním (`null` = bez věty). */
type AccountState = { readonly badge: BadgeKindName; readonly sentence: string | ByAssistant | null };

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
 * Přehled účtu nahoře na obrazovce Účet (návrh 22a, #315): tarif a jeho stav, minuty v ceně
 * (spotřeba se neukazuje, dokud ji server neměří, TODO(#321)), strop doplatku jen ke čtení (mění se přes Báru)
 * a řádek platby jen se zapnutými platbami (pilot ho nemá). Všechna čísla jsou z API, nic se nepočítá.
 */
export function AccountOverviewCard({ overview }: Props) {
  const { plan, minutes, overage_cap: overageCap, payment } = overview;
  const state = stateOf(overview);
  const assistant = useAssistant();

  return (
    <RowGroup>
      <View style={styles.block}>
        <View style={styles.heading}>
          <Text accessibilityRole="header" style={styles.plan}>
            {texts.plans[plan] ?? texts.unknownPlan}
          </Text>
          <Badge kind={state.badge} />
        </View>
        {state.sentence === null ? null : <Text style={styles.note}>{forAssistant(state.sentence, assistant)}</Text>}
      </View>
      <ListRow title={texts.minutesIncluded(minutes.included)} />
      <ListRow title={texts.overageCapTitle} subtitle={texts.overageCapNote(assistant)} trailing={{ kind: 'value', text: amountOf(overageCap) }} />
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

const styles = StyleSheet.create({
  block: { gap: spacing.s, paddingHorizontal: spacing.l, paddingVertical: spacing.m },
  heading: { flexDirection: 'row', flexWrap: 'wrap', alignItems: 'center', justifyContent: 'space-between', gap: spacing.s },
  plan: { ...typography.cardTitle, color: colors.text.ink },
  note: { ...typography.footnote, color: colors.text.gray },
});
