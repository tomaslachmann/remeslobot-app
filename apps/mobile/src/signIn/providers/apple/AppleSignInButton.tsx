import * as AppleAuthentication from 'expo-apple-authentication';
import { ActivityIndicator, StyleSheet, View } from 'react-native';
import { buttonAccessibilityState } from '../../../ui/controls/button/buttonLook';
import { buttonVariants } from '../../../ui/controls/button/buttonVariants';
import { frameStyle } from '../../../ui/controls/frame/frameStyle';
import { colors, controlSizes, opacity, radii, textColorStyle } from '../../../ui/theme';
import type { ProviderButtonProps } from '../ProviderMethod';

/** Velikost L jako ostatní tlačítka přihlášení (Apple chce tlačítko ne menší než ostatní). */
const height = controlSizes.L.height;

/**
 * Systémové tlačítko kreslí obrys asi 1,3 b uvnitř svého rámu nahoře i dole (změřeno na iOS 26.5:
 * 4 px ve snímku @3x; Apple to nedokumentuje). Pilulka „pracuju“ je o tolik nižší, ať tlačítko
 * při stisku vizuálně nenaroste; rám 52 zůstává.
 */
const systemOutlineInset = 4 / 3;

/** Popisek pro čtečku, když tlačítko nejde stisknout (systémové tlačítko pak čtečka nečte). */
const label = 'Pokračovat přes Apple';

/**
 * Systémové tlačítko „Pokračovat přes Apple“ (`ASAuthorizationAppleIDButton` z balíčku
 * `expo-apple-authentication`, který aplikace už má). Pravidla Apple (HIG, Sign in with Apple)
 * dovolují bílé tlačítko s černým obrysem na světlém podkladu; systémové tlačítko má oficiální
 * logo, schválený text v jazyce zařízení a poměry, které Apple vyžaduje, a poloměr smí
 * odpovídat ostatním tlačítkům (pilulka).
 *
 * Systémové tlačítko neumí stav vypnuto ani „pracuju“ a obsah skrýt nejde. Při „pracuju“
 * proto na jeho místě stojí stejný rám (bílá pilulka s obrysem) s indikátorem, jako drží rám
 * naše tlačítko a Google; vypnuté zbledne. V obou stavech je čtečce jedním tlačítkem s
 * popiskem a stavem nedostupné, stisk nic neudělá.
 */
export function AppleSignInButton({ onPress, busy, disabled }: ProviderButtonProps) {
  const state = buttonAccessibilityState({ disabled, busy });

  return (
    <View
      accessible={state.disabled}
      accessibilityRole={state.disabled ? 'button' : undefined}
      accessibilityLabel={state.disabled ? label : undefined}
      accessibilityState={state.disabled ? state : undefined}
      style={[disabled && styles.disabled, state.disabled && styles.blocked]}
    >
      {busy ? (
        <View style={[styles.busy, frameStyle(buttonVariants.outline.idle)]}>
          <ActivityIndicator {...textColorStyle(colors.text.ink)} />
        </View>
      ) : (
        <AppleAuthentication.AppleAuthenticationButton
          buttonType={AppleAuthentication.AppleAuthenticationButtonType.CONTINUE}
          buttonStyle={AppleAuthentication.AppleAuthenticationButtonStyle.WHITE_OUTLINE}
          cornerRadius={height / 2}
          onPress={() => {
            if (!state.disabled) onPress();
          }}
          style={styles.button}
        />
      )}
    </View>
  );
}

const styles = StyleSheet.create({
  button: { height },
  busy: { height: height - 2 * systemOutlineInset, marginVertical: systemOutlineInset, borderRadius: radii.pill, alignItems: 'center', justifyContent: 'center' },
  disabled: { opacity: opacity.disabled },
  blocked: { pointerEvents: 'none' },
});
