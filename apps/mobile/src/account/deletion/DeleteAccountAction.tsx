import { useRouter } from 'expo-router';
import { useState } from 'react';
import { StyleSheet, Text, View } from 'react-native';
import { networkFailure } from '@/api/rejection';
import { useSessionState } from '@/session/useSession';
import { useAnnouncement } from '@/ui/accessibility/useAnnouncement';
import { Button } from '@/ui/controls/button/Button';
import { BottomSheet } from '@/ui/sheet/BottomSheet';
import { InfoStrip } from '@/ui/status/strip/InfoStrip';
import { colors, spacing, typography } from '@/ui/theme';
import { deletionTexts as texts } from './deletionTexts';
import { useAccountDeletionCard } from './useAccountDeletionCard';

/**
 * Řádek „Smazat účet“ v Účtu (#1628, UC-6): list nabídne stažení dat a po volbě otevře v rozhovoru tutéž kartu,
 * jako když to řemeslník řekne Báře. Podpis je až na kartě. U účtu, který už ke smazání je, řádek není:
 * obnovení nabízí pruh v rozhovoru.
 */
export function DeleteAccountAction({ companyId }: { companyId: string }) {
  const router = useRouter();
  const session = useSessionState();
  const card = useAccountDeletionCard(companyId);
  const [step, setStep] = useState<'closed' | 'export' | 'preparing'>('closed');
  const [chosen, setChosen] = useState<boolean | null>(null);
  // Obsah listu se vymění pod fokusem, čtečka by o tom nevěděla.
  useAnnouncement(step === 'preparing' ? texts.preparing : null);

  if (session.status !== 'signedIn' || session.me.erase_at !== null) return null;

  const close = () => {
    if (!card.busy) setStep('closed');
  };
  const proceed = (withExport: boolean) => {
    setChosen(withExport);
    card.open(withExport, (proposalId) => {
      if (proposalId === null) return setStep('preparing');
      setStep('closed');
      router.dismissTo('/');
    });
  };
  const problem = card.online ? card.error : networkFailure.message;

  return (
    <>
      <Button
        label={texts.action}
        variant="irreversibleLink"
        onPress={() => {
          card.forgetError();
          setStep('export');
        }}
      />
      <BottomSheet visible={step !== 'closed'} title={step === 'preparing' ? texts.action : texts.exportTitle} onClose={close}>
        {step === 'preparing' ? (
          <View style={styles.body}>
            <Text style={styles.lead}>{texts.preparing}</Text>
            <Button label={texts.close} variant="secondary" onPress={close} />
          </View>
        ) : (
          <View style={styles.body}>
            {problem === null ? null : <InfoStrip kind="warning" message={problem} />}
            <Text style={styles.lead}>{texts.exportLead}</Text>
            <View style={styles.actions}>
              <Button label={texts.withExport} busy={card.busy && chosen === true} disabled={card.busy || !card.online} onPress={() => proceed(true)} />
              <Button label={texts.withoutExport} variant="outline" busy={card.busy && chosen === false} disabled={card.busy || !card.online} onPress={() => proceed(false)} />
              <Button label={texts.cancel} variant="secondary" disabled={card.busy} onPress={close} />
            </View>
          </View>
        )}
      </BottomSheet>
    </>
  );
}

const styles = StyleSheet.create({
  body: { gap: spacing.m },
  lead: { ...typography.callout, color: colors.text.ink },
  actions: { gap: spacing.s },
});
