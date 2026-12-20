import { useState, useSyncExternalStore } from 'react';
import { StyleSheet, Text, View } from 'react-native';
import type { BiometricKind, BiometricSetting } from '@/biometrics/BiometricLock';
import { useServices } from '@/services/ServicesContext';
import { Switch } from '@/ui/controls/switch/Switch';
import { InfoStrip } from '@/ui/status/strip/InfoStrip';
import { colors, spacing, typography } from '@/ui/theme';

/** Texty oddílu Odemykání v Účtu (#1632), volby agenta ke kontrole zakladatelem. Odvozené od toho, čím se telefon ověřuje. */
const texts = {
  title: 'Odemykání',
  toggle: { faceId: 'Odemykat Face ID', fingerprint: 'Odemykat otiskem' } as const satisfies Record<BiometricKind, string>,
  /** Co se stane po vypnutí (tabulka chování: další start bez ověření). */
  note: 'Když to vypneš, aplikace se příště otevře bez ověření.',
  failed: 'Ověření se nepovedlo, odemykání zůstává vypnuté.',
  unavailable: 'Telefon teď ověření nezvládne, odemykání zůstává vypnuté. Zkontroluj, že máš zapsaný obličej nebo otisk a nastavený kód telefonu.',
};

/**
 * Oddíl Odemykání v Účtu (#1632, otázka 4 v #210): přepínač odemykání aplikace Face ID nebo otiskem. Zapnutí
 * se nejdřív ověří (systémový dotaz), aby se řemeslník nezamkl; vypnutí platí od dalšího startu. Telefon bez
 * biometriky oddíl vůbec nemá.
 */
export function UnlockSection() {
  const { biometricLock } = useServices();
  const setting = useSyncExternalStore(biometricLock.subscribe, biometricLock.getSetting);
  const [busy, setBusy] = useState(false);
  const [failure, setFailure] = useState<string | null>(null);

  const toggle = async () => {
    setFailure(null);
    if (setting === 'on') return biometricLock.disable();
    setBusy(true);
    try {
      const outcome = await biometricLock.enable();
      if (outcome !== 'success') setFailure(outcome === 'unavailable' ? texts.unavailable : texts.failed);
    } finally {
      setBusy(false);
    }
  };

  return <UnlockView kind={biometricLock.kind()} setting={setting} busy={busy} failure={failure} onToggle={() => void toggle()} />;
}

type ViewProps = {
  readonly kind: BiometricKind;
  readonly setting: BiometricSetting;
  /** Běží ověření po zapnutí. */
  readonly busy: boolean;
  readonly failure: string | null;
  readonly onToggle: () => void;
};

/** Oddíl nad stavem odkudkoli (Účet, Storybook). */
export function UnlockView({ kind, setting, busy, failure, onToggle }: ViewProps) {
  if (setting === 'unavailable') return null;

  return (
    <View style={styles.section}>
      <Text accessibilityRole="header" style={styles.heading}>
        {texts.title}
      </Text>
      {failure === null ? null : <InfoStrip kind="warning" message={failure} />}
      <Switch label={texts.toggle[kind]} value={setting === 'on'} disabled={busy} onToggle={onToggle} />
      {setting === 'on' ? <Text style={styles.note}>{texts.note}</Text> : null}
    </View>
  );
}

const styles = StyleSheet.create({
  section: { gap: spacing.s, alignItems: 'stretch' },
  heading: { ...typography.sectionTitle, color: colors.text.ink },
  note: { ...typography.footnote, color: colors.text.gray },
});
