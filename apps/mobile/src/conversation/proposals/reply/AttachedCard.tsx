import { StyleSheet, Text, View } from 'react-native';
import { proposalTexts } from '@/conversation/proposals/proposalTexts';
import { useAnnouncement } from '@/ui/accessibility/useAnnouncement';
import { IconButton } from '@/ui/controls/iconButton/IconButton';
import { colors, radii, spacing, textColorStyle, typography } from '@/ui/theme';

type Props = {
  /** Pustí kartu: text z lišty zase půjde Báře jako zpráva. */
  readonly onDetach: () => void;
};

/**
 * Nad lištou, když je k ní připnutá karta (7j, #1084): říká, že to, co řemeslník napíše, je odpověď
 * na ni, a křížkem jde připnutí zrušit. Čtečka připnutí ohlásí, jakmile se objeví.
 */
export function AttachedCard({ onDetach }: Props) {
  const { attached, detach } = proposalTexts.reply;
  useAnnouncement(attached);

  return (
    <View style={styles.strip}>
      <Text style={styles.message}>{attached}</Text>
      <IconButton kind="close" accessibilityLabel={detach} onPress={onDetach} />
    </View>
  );
}

const styles = StyleSheet.create({
  strip: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: spacing.sm,
    paddingVertical: spacing.s,
    paddingStart: spacing.m,
    paddingEnd: spacing.s,
    borderRadius: radii.field,
    backgroundColor: colors.fill.surface,
  },
  message: { ...typography.footnote, flex: 1, ...textColorStyle(colors.text.ink) },
});
