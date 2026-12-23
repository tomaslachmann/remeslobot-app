import { useEffect } from 'react';
import { StyleSheet, View } from 'react-native';
import { networkFailure } from '@/api/rejection';
import { isOnline } from '@/connectivity/onlineSignal';
import { useServices } from '@/services/ServicesContext';
import { useSessionState } from '@/session/useSession';
import { calendarDay, longDate } from '@/time/calendar/calendarDates';
import { companyTimeZone } from '@/time/company/companyTimeZone';
import { zonedDate } from '@/time/zone/zonedDate';
import { InfoStrip } from '@/ui/status/strip/InfoStrip';
import { spacing } from '@/ui/theme';
import { deletionTexts as texts } from './deletionTexts';
import { useAccountDeletionCard } from './useAccountDeletionCard';

/** Jak často se v lhůtě čte `/me`, dokud je rozhovor vidět. */
export const PENDING_REFRESH_MS = 5_000;

/** Den smazání v pásmu firmy („22. ledna“). */
const eraseDay = (eraseAt: string) => {
  const { year, month, day } = zonedDate(new Date(eraseAt), companyTimeZone());

  return longDate(calendarDay(`${year}-${String(month).padStart(2, '0')}-${String(day).padStart(2, '0')}`));
};

type Props = {
  companyId: string;
  /** Rozhovor je vidět; překrytý `/me` nečte. */
  focused: boolean;
  /** Karta „Obnovit účet?“ v rozhovoru čeká; rozhovor k ní může sjet. */
  onCard: (proposalId: string) => void;
};

/**
 * Pruh v ochranné lhůtě (#1628, UC-7): kdy se účet smaže a „Obnovit účet“, které otevře kartu v rozhovoru.
 * Mimo lhůtu nic. Obnovení provede server po souhlasu na kartě na pozadí a žádnou zprávu o tom neposílá, proto se
 * `/me` čte opakovaně; jakmile `erase_at` zmizí, zmizí i pruh.
 */
export function AccountDeletionStrip(props: Props) {
  const state = useSessionState();
  const eraseAt = state.status === 'signedIn' ? state.me.erase_at : null;

  return eraseAt === null ? null : <PendingStrip {...props} eraseAt={eraseAt} />;
}

function PendingStrip({ companyId, focused, onCard, eraseAt }: Props & { eraseAt: string }) {
  const { session } = useServices();
  const card = useAccountDeletionCard(companyId);

  useEffect(() => {
    if (!focused) return;
    const timer = setInterval(() => {
      if (isOnline()) void session.refresh({ quiet: true });
    }, PENDING_REFRESH_MS);

    return () => clearInterval(timer);
  }, [focused, session]);

  const problem = card.error === null ? null : card.online ? card.error : networkFailure.message;

  return (
    <View style={styles.strip}>
      <InfoStrip
        kind="warning"
        message={texts.pending(eraseDay(eraseAt))}
        action={{
          label: texts.restore,
          disabled: card.busy || !card.online,
          onPress: () =>
            card.open(false, (proposalId) => {
              if (proposalId !== null) onCard(proposalId);
            }),
        }}
      />
      {problem === null ? null : <InfoStrip kind="warning" message={problem} />}
    </View>
  );
}

const styles = StyleSheet.create({
  strip: { paddingHorizontal: spacing.l, paddingBottom: spacing.s, gap: spacing.s },
});
