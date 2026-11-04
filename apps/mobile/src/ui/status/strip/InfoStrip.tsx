import { StyleSheet, Text, View } from 'react-native';
import { useAnnouncement } from '../../accessibility/useAnnouncement';
import { Icon } from '../../icon/Icon';
import { colors, radii, spacing, stripSizes, textColorStyle, typography } from '../../theme';
import { stripKinds, type StripKindName } from './stripKinds';

type Props = { kind: StripKindName; message: string };

/**
 * Proužek s informací (návrh „Stavy a odznaky“), např. „Nejsi online. Ukazuju poslední
 * stav.“ Celá věta, žádné zkracování. Upozornění čtečka ohlásí, jakmile se objeví.
 */
export function InfoStrip({ kind, message }: Props) {
  const look = stripKinds[kind];

  useAnnouncement(look.announce ? message : null);

  return (
    <View style={[styles.strip, { backgroundColor: look.background }]}>
      <Icon name={look.icon} size={stripSizes.iconSize} tint={look.tint} />
      <Text style={styles.message}>{message}</Text>
    </View>
  );
}

const styles = StyleSheet.create({
  strip: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: spacing.sm,
    paddingVertical: spacing.sm,
    paddingHorizontal: spacing.m,
    borderRadius: radii.field,
  },
  message: { ...typography.footnote, flex: 1, ...textColorStyle(colors.text.inkSoft) },
});
