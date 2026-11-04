import { Image, Pressable, StyleSheet, Text } from 'react-native';
import { BusyContent } from '../../../ui/controls/button/BusyContent';
import { buttonAccessibilityState } from '../../../ui/controls/button/buttonLook';
import { frameStyle } from '../../../ui/controls/frame/frameStyle';
import { brandColors, controlSizes, opacity, radii, textColorStyle } from '../../../ui/theme';
import type { ProviderButtonProps } from '../ProviderMethod';
import { googleButtonForm } from './googleButtonForm';
import { googleButtonLook } from './googleButtonLooks';
import { useGoogleSans } from './font/useGoogleSans';

/** Text tlačítka: česky „Continue with Google“, pravidla Google překlad doporučují. */
const label = 'Pokračovat přes Google';

/**
 * Logo „G“ z oficiálních podkladů Google (signin-assets.zip, iOS, světlé téma) bez úprav:
 * jen vyříznuté z tlačítka bez textu (20 × 20 v rámu 44, @4x), barvy ani tvar se nemění.
 */
const logo = require('./googleLogo.png');

/** Velikost L jako ostatní tlačítka přihlášení, Google tak není méně výrazný (pravidla Google). */
const form = googleButtonForm(controlSizes.L.height);

/**
 * Tlačítko „Pokračovat přes Google“ podle pravidel značky Google: světlé téma, pilulka,
 * barevné „G“, písmo Google Sans Medium (jen tady, rozhodnutí zakladatele v PR #437)
 * a rozměry z pravidel zvětšené na výšku L.
 */
export function GoogleSignInButton({ onPress, busy, disabled }: ProviderButtonProps) {
  const state = buttonAccessibilityState({ disabled, busy });
  const font = useGoogleSans();

  return (
    <Pressable
      accessibilityRole="button"
      accessibilityLabel={label}
      accessibilityState={state}
      disabled={state.disabled}
      onPress={onPress}
      style={({ pressed }) => [styles.button, frameStyle(googleButtonLook({ pressed, busy }), form.padding), disabled && styles.disabled]}
    >
      <BusyContent busy={busy} tint={brandColors.google.text} gap={form.gap}>
        <Image source={logo} style={styles.logo} accessibilityIgnoresInvertColors />
        <Text style={[form.label, font, styles.label, textColorStyle(brandColors.google.text)]}>{label}</Text>
      </BusyContent>
    </Pressable>
  );
}

const styles = StyleSheet.create({
  button: { minHeight: form.height, borderRadius: radii.pill, alignItems: 'center', justifyContent: 'center' },
  logo: { width: form.logo, height: form.logo },
  label: { flexShrink: 1 },
  disabled: { opacity: opacity.disabled },
});
