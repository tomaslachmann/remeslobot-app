import { StyleSheet, Text, View } from 'react-native';
import { proposalTexts } from '@/conversation/proposals/proposalTexts';
import { useAnnouncement } from '@/ui/accessibility/useAnnouncement';
import { IconButton } from '@/ui/controls/iconButton/IconButton';
import { colors, radii, spacing, textColorStyle, typography } from '@/ui/theme';

type Props = {
  /** Pustí kartu: text z lišty zase půjde Báře jako zpráva. */
  readonly onDetach: () => void;
  /** Odpověď na kartu odchází: pustit ji teď nejde, jako nejde ťuknout na její rám. */
  readonly disabled?: boolean;
};

/**
 * Nad lištou, když je k ní připojená karta, ke které se odpovídá (7j, #1084): říká, že to, co řemeslník
 * napíše, je odpověď na ni, a křížkem jde kartu pustit. Čtečka to ohlásí, jakmile se proužek objeví.
 */
export function AttachedCard({ onDetach, disabled = false }: Props) {
  const { attached, detach } = proposalTexts.reply;
  useAnnouncement(attached);

  return (
    <View style={styles.strip}>
      <Text style={styles.message}>{attached}</Text>
      <IconButton kind="close" accessibilityLabel={detach} onPress={onDetach} disabled={disabled} />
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
