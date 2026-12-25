import { Pressable, StyleSheet, View } from 'react-native';
import { Icon } from '@/ui/icon/Icon';
import { emberPlaces, opacity, radii } from '@/ui/theme';
import { touchSlop } from '@/ui/controls/button/buttonShapes';
import { iconButtonKinds, type IconButtonKindName } from './iconButtonKinds';

type Props = {
  kind: IconButtonKindName;
  onPress: () => void;
  /** Přesnější popisek pro čtečku („Zpět k Báře“); jinak popisek druhu. */
  accessibilityLabel?: string;
  disabled?: boolean;
  expanded?: boolean;
  /** Proč je tlačítko neaktivní nebo co udělá; čtečka to přečte za popiskem. */
  accessibilityHint?: string | undefined;
  /** Vzhled při stisku bez ťuknutí; jen příběh ve Storybooku. */
  testOnly_pressed?: boolean;
};

/**
 * Kulaté tlačítko jen s ikonou (mikrofon, nahrávání, odeslat, zpět, zavřít) z registru
 * `iconButtonKinds`. Menší než 44 (odeslat v poli 38) má zvětšenou plochu dotyku.
 */
export function IconButton({ kind, onPress, accessibilityLabel, disabled = false, expanded, accessibilityHint, testOnly_pressed }: Props) {
  const look = iconButtonKinds[kind];
  const circle = { width: look.size, height: look.size, borderRadius: radii.pill };

  return (
    <Pressable
      accessibilityRole="button"
      accessibilityLabel={accessibilityLabel ?? look.label}
      accessibilityHint={accessibilityHint}
      accessibilityState={{ disabled, ...(expanded === undefined ? {} : { expanded }) }}
      disabled={disabled}
      hitSlop={touchSlop(look.size)}
      onPress={onPress}
      testOnly_pressed={testOnly_pressed}
      style={({ pressed }) => [
        styles.button,
        circle,
        { backgroundColor: emberPlaces.recordButton(pressed ? look.pressedBackground : look.background) },
        disabled && styles.disabled,
      ]}
    >
      {look.halo ? (
        <View style={[styles.halo, haloInset(look.halo.width), { backgroundColor: emberPlaces.recordButton(look.halo.fill) }]} />
      ) : null}
      <Icon name={look.icon} size={look.iconSize} tint={look.tint} />
    </Pressable>
  );
}

/** Kruh přesahuje tlačítko o svou šířku na každou stranu, rozvržení neposouvá. */
function haloInset(width: number) {
  return { top: -width, left: -width, right: -width, bottom: -width };
}

const styles = StyleSheet.create({
  button: { alignItems: 'center', justifyContent: 'center' },
  halo: { position: 'absolute', borderRadius: radii.pill, opacity: opacity.halo },
  disabled: { opacity: opacity.disabled },
});
