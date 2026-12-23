import { useRouter } from 'expo-router';
import type { ReactNode } from 'react';
import { StyleSheet, Text, View } from 'react-native';
import { ReadStatus } from '@/drawer/status/DrawerStatus';
import { DrawerPage } from '@/drawer/page/DrawerPage';
import { useSessionState } from '@/session/useSession';
import { PageHeader } from '@/ui/headers/page/PageHeader';
import { colors, spacing, typography } from '@/ui/theme';
import { accountTexts as texts } from './accountTexts';
import { CompanySection } from './company/CompanySection';
import { DeleteAccountAction } from './deletion/DeleteAccountAction';
import { AccessGrantsSection } from './accessGrants/AccessGrantsSection';
import { DevicesSection } from './devices/DevicesSection';
import { ReadableDocumentLinks } from './documents/ReadableDocumentLinks';
import { AccountOverviewCard } from './overview/AccountOverviewCard';
import { useAccountOverview, type AccountRead } from './overview/useAccountOverview';
import { SettingsSection } from './settings/SettingsSection';
import { SignOutAction } from './signOut/SignOutAction';
import { UnlockSection } from './unlock/UnlockSection';

/**
 * Obrazovka Účet (#315, návrh 22a) z odkazu „Účet a předplatné“ pod dlaždicemi celého šuplíku:
 * přehled účtu firmy `companyId` (#1630), dokumenty k přečtení a odhlášení tohoto telefonu.
 * Každý uživatel firmy je vlastník, role se nerozlišují.
 */
export function AccountScreen({ companyId }: { companyId: string }) {
  const router = useRouter();
  const session = useSessionState();
  const read = useAccountOverview(companyId);
  const me = session.status === 'signedIn' ? session.me : null;
  const company = me?.companies.find(({ id }) => id === companyId);
  const lead = [me?.name, company?.name].filter((part) => part !== undefined && part !== null).join(' · ');

  return (
    <AccountView read={read} lead={lead === '' ? undefined : lead} onBack={() => router.back()} company={<CompanySection companyId={companyId} />} settings={<SettingsSection companyId={companyId} />} access={<AccessGrantsSection companyId={companyId} />} devices={<DevicesSection />} unlock={<UnlockSection />} documents={<ReadableDocumentLinks />} signOut={<><SignOutAction /><DeleteAccountAction companyId={companyId} /></>} />
  );
}

type ViewProps = {
  read: AccountRead;
  /** Kdo a jaká firma („František Hájek · Hájek podlahy“); bez jména nic. */
  lead: string | undefined;
  onBack: () => void;
  /** Oddíl Firma (`CompanySection`); Storybook dosadí vlastní. */
  company: ReactNode;
  /** Oddíl Nastavení (`SettingsSection`); Storybook dosadí vlastní. */
  settings: ReactNode;
  /** Oddíl Přístupy (`AccessGrantsSection`); Storybook dosadí vlastní. */
  access: ReactNode;
  /** Oddíl Zařízení (`DevicesSection`); Storybook dosadí vlastní. */
  devices: ReactNode;
  /** Přepínač odemykání (`UnlockSection`); Storybook dosadí vlastní. */
  unlock: ReactNode;
  /** Odkazy na dokumenty k přečtení (`ReadableDocumentLinks`); Storybook dosadí vlastní. */
  documents: ReactNode;
  /** Odhlášení a smazání účtu (`SignOutAction`, `DeleteAccountAction`); Storybook dosadí vlastní. */
  signOut: ReactNode;
};

/**
 * Podoba obrazovky Účet nad daty odkudkoli (obrazovka, Storybook): hlavička se zpět do šuplíku,
 * stav čtení (načítání, chyba se „Zkusit znovu“), přehled, oddíly Firma, Nastavení, Přístupy, Zařízení a Odemykání, dokumenty a odhlášení.
 * Oddíly, dokumenty a odhlášení jsou vidět i bez přehledu: každý oddíl si čte sám a odhlásit se jde i bez spojení
 * se serverem přehledu.
 */
export function AccountView({ read, lead, onBack, company, settings, access, devices, unlock, documents, signOut }: ViewProps) {
  const { overview, loading, failure, retry } = read;

  return (
    <DrawerPage>
      <PageHeader title={texts.title} {...(lead === undefined ? {} : { lead })} back={{ label: texts.back, onPress: onBack }} />
      <ReadStatus loaded={overview !== null} loading={loading} failure={failure} retry={retry} loadingLabel={texts.loading} />
      {overview === null ? null : <AccountOverviewCard overview={overview} />}
      {company}
      {settings}
      {access}
      {devices}
      {unlock}
      <View style={styles.section}>
        <Text accessibilityRole="header" style={styles.heading}>
          {texts.documentsTitle}
        </Text>
        {documents}
      </View>
      <View style={styles.footer}>{signOut}</View>
    </DrawerPage>
  );
}

const styles = StyleSheet.create({
  section: { gap: spacing.s, alignItems: 'flex-start' },
  heading: { ...typography.sectionTitle, color: colors.text.ink },
  footer: { flexDirection: 'row', flexWrap: 'wrap', justifyContent: 'space-between', gap: spacing.m },
});
