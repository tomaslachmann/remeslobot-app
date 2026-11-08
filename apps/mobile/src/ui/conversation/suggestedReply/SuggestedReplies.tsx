import { StyleSheet, View } from 'react-native';
import { Button } from '@/ui/controls/button/Button';
import type { IconName } from '@/ui/icon/icons';
import { spacing } from '@/ui/theme';

/** Navrhovaná odpověď: věta, kterou bys Báře řekl, a ikona před ní („Zavolám mu sám.“). */
export type SuggestedReply = { readonly label: string; readonly icon?: IconName };

type Props = {
  replies: readonly SuggestedReply[];
  /** Ťuknutí na odpověď; obrazovka ji pošle Báře a ukáže jako tvoji bublinu. */
  onReply: (reply: SuggestedReply) => void;
  /** Dokud odpověď nejde poslat (třeba už odchází), ťuknutí nic neudělá. */
  disabled?: boolean;
  /** Proč odpovědi nejdou poslat; čtečka to přečte za popiskem. */
  hint?: string | undefined;
};

/**
 * Navrhované odpovědi pod větou Báry (návrh „Navrhovaná odpověď“): bílé bubliny čekající na
 * ťuknutí, zarovnané doprava jako tvoje zprávy a zalomené do řádků. Každá je tlačítko
 * `reply` z registru tlačítek.
 */
export function SuggestedReplies({ replies, onReply, disabled = false, hint }: Props) {
  return (
    <View style={styles.replies}>
      {replies.map((reply) => (
        <Button key={reply.label} variant="reply" label={reply.label} icon={reply.icon} disabled={disabled} accessibilityHint={hint} onPress={() => onReply(reply)} />
      ))}
    </View>
  );
}

const styles = StyleSheet.create({
  replies: { flexDirection: 'row', flexWrap: 'wrap', justifyContent: 'flex-end', gap: spacing.s },
});
