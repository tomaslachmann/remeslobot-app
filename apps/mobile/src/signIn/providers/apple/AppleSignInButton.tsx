import * as AppleAuthentication from 'expo-apple-authentication';
import { StyleSheet, View } from 'react-native';
import { BusyContent } from '../../../ui/controls/button/BusyContent';
import { colors, controlSizes, opacity } from '../../../ui/theme';
import type { ProviderButtonProps } from '../ProviderMethod';

/** Velikost L jako ostatní tlačítka přihlášení (Apple chce tlačítko ne menší než ostatní). */
const height = controlSizes.L.height;

/**
 * Systémové tlačítko „Pokračovat přes Apple“ (`ASAuthorizationAppleIDButton` z balíčku
 * `expo-apple-authentication`, který aplikace už má). Pravidla Apple (HIG, Sign in with Apple)
 * dovolují bílé tlačítko s černým obrysem na světlém podkladu; systémové tlačítko má oficiální
 * logo, schválený text v jazyce zařízení a poměry, které Apple vyžaduje, a poloměr smí
 * odpovídat ostatním tlačítkům (pilulka). Vlastní kresba by potřebovala logo z podkladů Apple,
 * ty se stahují jen se souhlasem s licencí.
 *
 * Při „pracuju“ zůstane tlačítko skryté na místě a točí se indikátor jako u našeho tlačítka.
 * Systémové tlačítko neumí stav vypnuto, proto stisk vypnutého a pracujícího nic neudělá
 * a vypnuté zbledne.
 */
export function AppleSignInButton({ onPress, busy, disabled }: ProviderButtonProps) {
  const blocked = busy || disabled;

  return (
    <View style={[styles.frame, disabled && styles.disabled, blocked && styles.blocked]}>
      <BusyContent busy={busy} tint={colors.text.ink}>
        <AppleAuthentication.AppleAuthenticationButton
          buttonType={AppleAuthentication.AppleAuthenticationButtonType.CONTINUE}
          buttonStyle={AppleAuthentication.AppleAuthenticationButtonStyle.WHITE_OUTLINE}
          cornerRadius={height / 2}
          onPress={() => {
            if (!blocked) onPress();
          }}
          style={styles.button}
        />
      </BusyContent>
    </View>
  );
}

const styles = StyleSheet.create({
  frame: { justifyContent: 'center' },
  button: { flex: 1, height },
  disabled: { opacity: opacity.disabled },
  blocked: { pointerEvents: 'none' },
});
