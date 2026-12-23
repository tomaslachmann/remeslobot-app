import { useRouter } from 'expo-router';
import { StyleSheet, Text, View } from 'react-native';
import { ReadStatus } from '@/drawer/status/DrawerStatus';
import { Button } from '@/ui/controls/button/Button';
import { EmptyState } from '@/ui/drawer/emptyState/EmptyState';
import { ListRow } from '@/ui/drawer/listRow/ListRow';
import { RowGroup } from '@/ui/drawer/rowGroup/RowGroup';
import { useLeaveOnce } from '@/ui/screen/useLeaveOnce';
import { colors, spacing, typography } from '@/ui/theme';
import { companyRows } from './companyRows';
import { companyTexts as texts } from './companyTexts';
import { useCompanyDetails, type CompanyRead } from './useCompanyDetails';
import { useAssistant } from '@/ui/identity/assistant/assistantIdentity';

/**
 * Oddíl Firma v Účtu (#1560): údaje firmy pro doklady a bankovní účty, jen ke čtení. „Změnit“ otevře
 * rozhovor s Bárou stejnou cestou jako „Změnit“ v Dohodách; jen jednou, druhé ťuknutí už nic neudělá.
 * Žádný formulář, údaje i účty se mění větou (zakladatel 25. 11. 2026).
 */
export function CompanySection({ companyId }: { companyId: string }) {
  const router = useRouter();
  const once = useLeaveOnce();

  return <CompanyView read={useCompanyDetails(companyId)} onChange={once(() => router.dismissTo('/'))} />;
}

type ViewProps = {
  readonly read: CompanyRead;
  /** Otevře rozhovor s Bárou. */
  readonly onChange: () => void;
};

/** Oddíl nad daty odkudkoli (Účet, Storybook): stav čtení, údaje, účty (nebo prázdný stav) a „Změnit“. */
export function CompanyView({ read: { details, loading, failure, retry }, onChange }: ViewProps) {
  const assistant = useAssistant();

  return (
    <View style={styles.section}>
      <Text accessibilityRole="header" style={styles.heading}>
        {texts.title}
      </Text>
      <ReadStatus loaded={details !== null} loading={loading} failure={failure} retry={retry} loadingLabel={texts.loading} />
      {details === null ? null : (
        <>
          <RowGroup>
            {companyRows(details).map(({ key, label, value, source }) => (
              <ListRow key={key} title={value} subtitle={source === null ? label : `${label} · ${source}`} />
            ))}
          </RowGroup>
          <Text accessibilityRole="header" style={styles.subheading}>
            {texts.accountsTitle}
          </Text>
          {details.bank_accounts.length === 0 ? (
            <EmptyState title={texts.noAccounts.title} message={texts.noAccounts.message(assistant)} />
          ) : (
            <RowGroup>
              {details.bank_accounts.map(({ number, iban, default: isDefault }) => (
                <ListRow key={iban} title={number} subtitle={texts.ibanOf(iban)} {...(isDefault ? { trailing: { kind: 'value', text: texts.defaultAccount } as const } : {})} />
              ))}
            </RowGroup>
          )}
          <View style={styles.action}>
            <Button label={texts.change} accessibilityLabel={texts.changeSpoken(assistant)} variant="outline" size="S" onPress={onChange} />
          </View>
        </>
      )}
    </View>
  );
}

const styles = StyleSheet.create({
  section: { gap: spacing.s, alignItems: 'stretch' },
  heading: { ...typography.sectionTitle, color: colors.text.ink },
  action: { alignItems: 'flex-start' },
  subheading: { ...typography.calloutStrong, color: colors.text.ink },
});
