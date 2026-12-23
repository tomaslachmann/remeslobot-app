import { Pressable, StyleSheet, Text } from 'react-native';
import { Icon } from '@/ui/icon/Icon';
import type { IconName } from '@/ui/icon/icons';
import { textColorStyle, type ControlSize } from '@/ui/theme';
import { frameStyle } from '@/ui/controls/frame/frameStyle';
import { BusyContent } from './BusyContent';
import { buttonAccessibilityState, buttonLook } from './buttonLook';
import { buttonShapes } from './buttonShapes';
import { buttonVariants, type ButtonVariantName } from './buttonVariants';
import { CHROME_MAX_FONT_SCALE } from '@/ui/accessibility/useLargeText';

type Props = {
  label: string;
  /** Popisek pro čtečku, když říká víc než vidí oko (které ze dvou stejných tlačítek); jinak `label`. */
  accessibilityLabel?: string | undefined;
  onPress: () => void;
  variant?: ButtonVariantName;
  size?: ControlSize;
  /** Ikona vlevo od popisku (Navigovat, Stáhnout). */
  icon?: IconName;
  disabled?: boolean;
  busy?: boolean;
  /** Proč je tlačítko neaktivní nebo co udělá; čtečka to přečte za popiskem. */
  accessibilityHint?: string | undefined;
  /** Vzhled při stisku bez ťuknutí; jen příběh ve Storybooku ho ukazuje vedle klidu. */
  testOnly_pressed?: boolean;
};

/**
 * Tlačítko ve variantě z registru `buttonVariants` a velikosti L / M / S. Šířka je podle
 * obsahu; přes celou šířku ho roztáhne rozvržení (akce dole na obrazovce). Při „pracuju“
 * zůstane popisek skrytý na svém místě, takže tlačítko nezmění šířku.
 */
export function Button({ label, accessibilityLabel = label, onPress, variant = 'primary', size = 'L', icon, disabled = false, busy = false, accessibilityHint, testOnly_pressed }: Props) {
  const { shape, ...looks } = buttonVariants[variant];
  const form = buttonShapes[shape](size);
  const state = buttonAccessibilityState({ disabled, busy });
  const lookOf = (pressed: boolean) => buttonLook(looks, { disabled, busy, pressed });

  return (
    <Pressable
      accessibilityRole="button"
      accessibilityLabel={accessibilityLabel}
      accessibilityHint={accessibilityHint}
      accessibilityState={state}
      disabled={state.disabled}
      hitSlop={form.hitSlop}
      onPress={onPress}
      testOnly_pressed={testOnly_pressed}
      style={({ pressed }) => [styles.button, form.frame, frameStyle(lookOf(pressed), form.padding)]}
    >
      {({ pressed }) => (
        <BusyContent busy={busy} tint={lookOf(pressed).label}>
          {icon ? <Icon name={icon} size={form.iconSize} tint={lookOf(pressed).label} /> : null}
          <Text maxFontSizeMultiplier={CHROME_MAX_FONT_SCALE} style={[form.label, styles.label, textColorStyle(lookOf(pressed).label)]}>{label}</Text>
        </BusyContent>
      )}
    </Pressable>
  );
}

const styles = StyleSheet.create({
  button: { alignItems: 'center', justifyContent: 'center' },
  label: { textAlign: 'center', flexShrink: 1 },
});
