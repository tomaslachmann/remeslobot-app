import { useRouter } from 'expo-router';
import { useState } from 'react';
import { StyleSheet, Text, View } from 'react-native';
import { answer } from '@/api/answer';
import { useServices } from '@/services/ServicesContext';
import { useLeaveOnce } from '@/ui/screen/useLeaveOnce';
import { colors, spacing, typography } from '@/ui/theme';
import { ReadStatus } from '../../status/DrawerStatus';
import { useDrawerRead, type DrawerRead } from '../../source/useDrawerRead';
import type { DrawerSectionContentProps } from '../drawerSection';
import { agreementsParts, type DrawerAgreements } from './agreementsParts';
import { forAssistant, useAssistant } from '@/ui/identity/assistant/assistantIdentity';
import { agreementsTexts } from './agreementsTexts';
import { EndAgreementSheet } from './ending/EndAgreementSheet';

/** Dohody firmy `companyId` (`GET …/drawer/agreements`, #1317), v cache šuplíku jako ostatní čtení. */
function useAgreements(companyId: string): DrawerRead<DrawerAgreements> {
  const { api } = useServices();

  return useDrawerRead(companyId, ['agreements'], () => answer(api.GET('/companies/{company}/drawer/agreements', { params: { path: { company: companyId } } })));
}

/**
 * Obsah přihrádky Dohody (#295, návrh 33): úvod a oddíly z registru `agreementsParts` v jeho pořadí, každý
 * s pořadím v nadpisu. „Změnit“ u položky otevře rozhovor s Bárou, kde se dohoda mění větou; jen jednou,
 * druhé ťuknutí už nic nepošle. Odškrtnutá dohoda otevře otázku, jestli ji zrušit ({@link EndAgreementSheet}, #2538); nic se tu nevyplňuje.
 */
export function AgreementsContent({ companyId }: DrawerSectionContentProps) {
  const router = useRouter();
  const once = useLeaveOnce();
  const [ending, setEnding] = useState<string | null>(null);

  return (
    <>
      <AgreementsView read={useAgreements(companyId)} onChange={once(() => router.dismissTo('/'))} onEnd={setEnding} now={new Date()} />
      {ending === null ? null : <EndAgreementSheet companyId={companyId} versionId={ending} onClose={() => setEnding(null)} />}
    </>
  );
}

type ViewProps = {
  readonly read: DrawerRead<DrawerAgreements>;
  /** Otevře rozhovor s Bárou. */
  readonly onChange: () => void;
  /** Zeptá se, jestli dohodu s touhle verzí zrušit. */
  readonly onEnd: (versionId: string) => void;
  /** Kdy se přihrádka otevřela: podle toho paměť ještě platí, nebo už ne. */
  readonly now: Date;
};

/** Dohody nad daty odkudkoli (přihrádka, Storybook): stav čtení a pod ním úvod a oddíly, které se mají ukázat. */
export function AgreementsView({ read: { data, loading, failure, retry }, onChange, onEnd, now }: ViewProps) {
  const assistant = useAssistant();
  const parts = data === null ? [] : agreementsParts.filter(({ shown }) => shown?.(data) ?? true);

  return (
    <View style={styles.content}>
      <ReadStatus loaded={data !== null} loading={loading} failure={failure} retry={retry} loadingLabel={agreementsTexts.loading} />
      {data === null ? null : (
        <>
          <Text style={styles.lead}>{agreementsTexts.lead(assistant)}</Text>
          {parts.map(({ name, title, Body }, index) => (
            <View key={name} style={styles.part}>
              <Text accessibilityRole="header" style={styles.heading}>
                {agreementsTexts.heading(index + 1, forAssistant(title, assistant))}
              </Text>
              <Body agreements={data} onChange={onChange} onEnd={onEnd} now={now} />
            </View>
          ))}
        </>
      )}
    </View>
  );
}

const styles = StyleSheet.create({
  content: { gap: spacing.xl },
  lead: { ...typography.body, color: colors.text.inkSoft },
  part: { gap: spacing.s },
  heading: { ...typography.sectionTitle, color: colors.text.ink },
});
