import { StyleSheet, Text, View } from 'react-native';
import { identitySizes, textColorStyle } from '@/ui/theme';
import type { IdentitySize } from '@/ui/identity/identitySize';
import { avatarInitials } from './avatarInitials';
import { avatarTone, type AvatarInput, type AvatarKindName } from './avatarKinds';
import { avatarRings, type AvatarRingName } from './avatarRings';

/**
 * Druh avataru a to, co potřebuje: člověk (`kind="person"`) stabilní ID z API, které určí
 * jeho barvu navždy (`personColor`); vlastní avatar (`kind="self"`) nic.
 */
type KindProps = { [Kind in AvatarKindName]: { readonly kind: Kind } & AvatarInput<Kind> }[AvatarKindName];

type Props = KindProps & {
  /** Iniciály, jak je ukázat („JH“, „N“); skládá je volající z dat, ne komponenta ze jména. */
  initials: string;
  /** Celé jméno pro čtečku. */
  name: string;
  size: IdentitySize;
  /** Prstenec kolem kolečka; papírový nad podkladem v barvě člověka (17a). Výchozí žádný. */
  ring?: AvatarRingName;
};

/**
 * Avatar (návrh „Identita“, 8a): kolečko s iniciálami v barvě druhu z registru `avatarKinds`.
 * U člověka je text tmavý odstín téže barvy, nikdy bílý (8b, pravidlo 2). Velikosti jako
 * koule Báry, prstenec z registru `avatarRings`.
 */
export function Avatar(props: Props) {
  const { initials, name, size, ring = 'none' } = props;
  const diameter = identitySizes[size];
  const tone = avatarTone(props.kind, props);

  return (
    <View
      accessible
      accessibilityRole="image"
      accessibilityLabel={name}
      style={[styles.circle, { width: diameter, height: diameter, borderRadius: diameter / 2, backgroundColor: tone.background, boxShadow: avatarRings[ring] }]}
    >
      <Text allowFontScaling={false} numberOfLines={1} style={[avatarInitials[size], textColorStyle(tone.foreground)]}>
        {initials}
      </Text>
    </View>
  );
}

const styles = StyleSheet.create({ circle: { alignItems: 'center', justifyContent: 'center', overflow: 'hidden' } });
