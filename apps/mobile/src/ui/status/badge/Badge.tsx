import { StyleSheet, Text, View } from 'react-native';
import { Icon } from '@/ui/icon/Icon';
import { badgeSizes, radii, textColorStyle, typography } from '@/ui/theme';
import { badgeKinds, type BadgeKindName } from './badgeKinds';
import { CHROME_MAX_FONT_SCALE } from '@/ui/accessibility/useLargeText';

type Props = {
  kind: BadgeKindName;
  /**
   * Slova místo slova druhu, když je skládají data (věta stavu zakázky se jménem zákazníka,
   * „Čeká na Novákovou“); vzhled a ikonu dá dál druh. Bez nich odznak řekne slovo druhu.
   */
  text?: string;
};

/**
 * Odznak stavu (návrh „Stavy a odznaky“): ikona a slovo na barevném podkladu z registru
 * `badgeKinds`. Slovo je vždy vidět; s velkým písmem odznak roste po strop
 * `CHROME_MAX_FONT_SCALE` a zalomí se, nic se nezkracuje.
 */
export function Badge({ kind, text }: Props) {
  const { label, icon, look } = badgeKinds[kind];

  return (
    <View style={[styles.badge, { backgroundColor: look.background }]}>
      {icon ? <Icon name={icon} size={badgeSizes.iconSize} tint={look.foreground} /> : null}
      <Text maxFontSizeMultiplier={CHROME_MAX_FONT_SCALE} style={[styles.label, textColorStyle(look.foreground)]}>{text ?? label}</Text>
    </View>
  );
}

const styles = StyleSheet.create({
  badge: {
    alignSelf: 'flex-start',
    maxWidth: '100%',
    flexDirection: 'row',
    alignItems: 'center',
    minHeight: badgeSizes.height,
    paddingHorizontal: badgeSizes.paddingHorizontal,
    gap: badgeSizes.gap,
    borderRadius: radii.pill,
  },
  label: { ...typography.caption, flexShrink: 1 },
});
