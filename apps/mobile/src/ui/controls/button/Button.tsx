import { ActivityIndicator, Pressable, StyleSheet, Text, View } from 'react-native';
import { Icon } from '../../icon/Icon';
import type { IconName } from '../../icon/icons';
import { opacity, spacing, textColorStyle, type ControlSize } from '../../theme';
import { buttonAccessibilityState, buttonFrameStyle, buttonLook } from './buttonLook';
import { buttonShapes } from './buttonShapes';
import { buttonVariants, type ButtonVariantName } from './buttonVariants';

type Props = {
  label: string;
  onPress: () => void;
  variant?: ButtonVariantName;
  size?: ControlSize;
  /** Ikona vlevo od popisku (Navigovat, Stáhnout, Apple, Google). */
  icon?: IconName;
  disabled?: boolean;
  busy?: boolean;
  /** Vzhled při stisku bez ťuknutí; jen příběh ve Storybooku ho ukazuje vedle klidu. */
  testOnly_pressed?: boolean;
};

/**
 * Tlačítko ve variantě z registru `buttonVariants` a velikosti L / M / S. Šířka je podle
 * obsahu; přes celou šířku ho roztáhne rozvržení (akce dole na obrazovce). Při „pracuju“
 * zůstane popisek skrytý na svém místě, takže tlačítko nezmění šířku.
 */
export function Button({ label, onPress, variant = 'primary', size = 'L', icon, disabled = false, busy = false, testOnly_pressed }: Props) {
  const { shape, ...looks } = buttonVariants[variant];
  const form = buttonShapes[shape](size);
  const state = buttonAccessibilityState({ disabled, busy });
  const lookOf = (pressed: boolean) => buttonLook(looks, { disabled, busy, pressed });

  return (
    <Pressable
      accessibilityRole="button"
      accessibilityLabel={label}
      accessibilityState={state}
      disabled={state.disabled}
      hitSlop={form.hitSlop}
      onPress={onPress}
      testOnly_pressed={testOnly_pressed}
      style={({ pressed }) => [styles.button, form.frame, buttonFrameStyle(lookOf(pressed))]}
    >
      {({ pressed }) => (
        <>
          <View style={[styles.content, busy && styles.hidden]}>
            {icon ? <Icon name={icon} size={form.iconSize} tint={lookOf(pressed).label} /> : null}
            <Text style={[form.label, styles.label, textColorStyle(lookOf(pressed).label)]}>{label}</Text>
          </View>
          {busy ? <ActivityIndicator style={StyleSheet.absoluteFill} {...textColorStyle(lookOf(pressed).label)} /> : null}
        </>
      )}
    </Pressable>
  );
}

const styles = StyleSheet.create({
  button: { alignItems: 'center', justifyContent: 'center' },
  content: { flexDirection: 'row', alignItems: 'center', gap: spacing.s },
  label: { textAlign: 'center', flexShrink: 1 },
  hidden: { opacity: opacity.hidden },
});
