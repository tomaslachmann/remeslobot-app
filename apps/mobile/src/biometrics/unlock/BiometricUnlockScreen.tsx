import { useState } from 'react';
import { StyleSheet, Text, View } from 'react-native';
import { biometricTexts, biometricUnlockTexts } from '@/biometrics/biometricTexts';
import { useServices } from '@/services/ServicesContext';
import { useSignOut } from '@/session/useSignOut';
import { Button } from '@/ui/controls/button/Button';
import { Icon } from '@/ui/icon/Icon';
import { Orb } from '@/ui/identity/orb/Orb';
import { screenHeadings } from '@/ui/screen/screenHeadings';
import { Screen } from '@/ui/screen/Screen';
import { colors, spacing, textColorStyle, typography } from '@/ui/theme';

const VERIFYING_ICON_SIZE = 26;

/**
 * Návrat obličejem (návrh 14a). „Použít telefonní číslo“ je běžné odhlášení, po kterém se
 * uživatel přihlásí znovu; bez nového přihlášení by únik obešel ochranu. Moje rozhodnutí
 * (implementace): ověření se spouští ťuknutím jako v návrhu, ne samo při otevření.
 */
export function BiometricUnlockScreen() {
  const { biometricLock } = useServices();
  const { signOut, busy: leaving, error } = useSignOut();
  const [verifying, setVerifying] = useState(false);
  const texts = biometricTexts[biometricLock.kind()];

  const unlock = async () => {
    setVerifying(true);
    await biometricLock.unlock();
    setVerifying(false);
  };

  return (
    <Screen
      heading="display"
      error={error}
      actions={
        <>
          <Button label={texts.unlock} icon="scanSmileyLine" onPress={() => void unlock()} busy={verifying} disabled={leaving} />
          <Button label={biometricUnlockTexts.usePhone} variant="link" onPress={() => void signOut()} busy={leaving} disabled={verifying} />
        </>
      }
    >
      <View style={styles.content}>
        <Orb size="large" />
        <Text accessibilityRole="header" style={[screenHeadings.display.title, styles.centered, textColorStyle(colors.text.ink)]}>
          {biometricUnlockTexts.greeting}
        </Text>
        {verifying ? (
          <View style={styles.verifying}>
            <Icon name="scanSmileyLine" size={VERIFYING_ICON_SIZE} tint={colors.text.ink} />
            <Text style={[typography.calloutStrong, textColorStyle(colors.text.ink)]}>{biometricUnlockTexts.verifying}</Text>
          </View>
        ) : null}
      </View>
    </Screen>
  );
}

const styles = StyleSheet.create({
  content: { alignItems: 'center', gap: spacing.xl },
  centered: { textAlign: 'center' },
  verifying: { flexDirection: 'row', alignItems: 'center', gap: spacing.sm },
});
