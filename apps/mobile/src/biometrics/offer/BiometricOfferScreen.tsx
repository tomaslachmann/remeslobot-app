import { useState } from 'react';
import { StyleSheet, Text, View } from 'react-native';
import { biometricOfferTexts, biometricTexts } from '@/biometrics/biometricTexts';
import { useServices } from '@/services/ServicesContext';
import { Button } from '@/ui/controls/button/Button';
import { Icon } from '@/ui/icon/Icon';
import { screenHeadings } from '@/ui/screen/screenHeadings';
import { Screen } from '@/ui/screen/Screen';
import { colors, radii, spacing, textColorStyle } from '@/ui/theme';

const TILE_SIZE = 88;
const ICON_SIZE = 52;

/** Nabídka odemykání po přihlášení (návrh 14a). Odmítnutí i neúspěch pustí uživatele dál. */
export function BiometricOfferScreen() {
  const { biometricLock } = useServices();
  const [busy, setBusy] = useState(false);
  const texts = biometricTexts[biometricLock.kind()];

  const enable = async () => {
    setBusy(true);
    await biometricLock.enable();
    setBusy(false);
  };

  return (
    <Screen
      heading="display"
      actions={
        <>
          <Button label={texts.enable} onPress={() => void enable()} busy={busy} />
          <Button label={biometricOfferTexts.decline} variant="link" disabled={busy} onPress={() => void biometricLock.decline()} />
        </>
      }
    >
      <View style={styles.content}>
        <View style={styles.tile}>
          <Icon name="scanSmileyLine" size={ICON_SIZE} tint={colors.text.ink} />
        </View>
        <Text accessibilityRole="header" style={[screenHeadings.display.title, textColorStyle(colors.text.ink)]}>
          {texts.offerTitle}
        </Text>
        <Text style={[screenHeadings.display.subtitle, textColorStyle(colors.text.ink)]}>{biometricOfferTexts.subtitle}</Text>
      </View>
    </Screen>
  );
}

const styles = StyleSheet.create({
  content: { gap: spacing.xl },
  tile: { width: TILE_SIZE, height: TILE_SIZE, borderRadius: radii.card, backgroundColor: colors.fill.surface, alignItems: 'center', justifyContent: 'center' },
});
