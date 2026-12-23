import { useRouter } from 'expo-router';
import { StyleSheet, Text, View } from 'react-native';
import { ReadStatus } from '@/drawer/status/DrawerStatus';
import { Button } from '@/ui/controls/button/Button';
import { ListRow } from '@/ui/drawer/listRow/ListRow';
import { RowGroup } from '@/ui/drawer/rowGroup/RowGroup';
import { useLeaveOnce } from '@/ui/screen/useLeaveOnce';
import { colors, spacing, typography } from '@/ui/theme';
import { settingsRows } from './settingsRows';
import { settingsTexts as texts } from './settingsTexts';
import { useAccountSettings, type SettingsRead } from './useAccountSettings';
import { useAssistant } from '@/ui/identity/assistant/assistantIdentity';

/**
 * Oddíl Nastavení v Účtu (#1062): jméno a hlas parťáka, oslovení, tvary jména, pracovní doba, obor, region a
 * výchozí místo, jen ke čtení. „Změnit“ otevře rozhovor s Bárou stejnou cestou jako v oddílu Firma; jen jednou, druhé ťuknutí už nic
 * neudělá. Žádný formulář, nastavení se mění větou (zakladatel 25. 11. 2026).
 */
export function SettingsSection({ companyId }: { companyId: string }) {
  const router = useRouter();
  const once = useLeaveOnce();

  return <SettingsView read={useAccountSettings(companyId)} onChange={once(() => router.dismissTo('/'))} />;
}

type ViewProps = {
  readonly read: SettingsRead;
  /** Otevře rozhovor s Bárou. */
  readonly onChange: () => void;
};

/** Oddíl nad daty odkudkoli (Účet, Storybook): stav čtení, údaje a „Změnit“. */
export function SettingsView({ read: { settings, nameForms, loading, failure, retry }, onChange }: ViewProps) {
  const assistant = useAssistant();

  return (
    <View style={styles.section}>
      <Text accessibilityRole="header" style={styles.heading}>
        {texts.title}
      </Text>
      <ReadStatus loaded={settings !== null} loading={loading} failure={failure} retry={retry} loadingLabel={texts.loading} />
      {settings === null ? null : (
        <>
          <RowGroup>
            {settingsRows(settings, nameForms, assistant).map(({ key, label, value }) => (
              <ListRow key={key} title={value} subtitle={label} />
            ))}
          </RowGroup>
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
});
