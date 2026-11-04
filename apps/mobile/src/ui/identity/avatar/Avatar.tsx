import { StyleSheet, Text, View } from 'react-native';
import { identitySizes } from '../../theme';
import type { IdentitySize } from '../identitySize';
import { avatarInitials } from './avatarInitials';
import { avatarKinds, type AvatarKindName } from './avatarKinds';

type Props = {
  /** Člověk (výchozí), nebo vlastní avatar uživatele. */
  kind?: AvatarKindName;
  /** Stabilní ID člověka z API; u člověka určí jeho barvu navždy (`personColor`). */
  personId: string;
  /** Iniciály, jak je ukázat („JH“, „N“); skládá je volající z dat, ne komponenta ze jména. */
  initials: string;
  /** Celé jméno pro čtečku. */
  name: string;
  size: IdentitySize;
};

/**
 * Avatar (návrh „Identita“, 8a): kolečko s iniciálami v barvě druhu z registru `avatarKinds`.
 * U člověka je text tmavý odstín téže barvy, nikdy bílý (8b, pravidlo 2). Velikosti jako
 * koule Báry.
 */
export function Avatar({ kind = 'person', personId, initials, name, size }: Props) {
  const diameter = identitySizes[size];
  const tone = avatarKinds[kind].tone(personId);

  return (
    <View
      accessible
      accessibilityRole="image"
      accessibilityLabel={name}
      style={[styles.circle, { width: diameter, height: diameter, borderRadius: diameter / 2, backgroundColor: tone.background }]}
    >
      <Text allowFontScaling={false} numberOfLines={1} style={[avatarInitials[size], { color: tone.foreground }]}>
        {initials}
      </Text>
    </View>
  );
}

const styles = StyleSheet.create({ circle: { alignItems: 'center', justifyContent: 'center', overflow: 'hidden' } });
