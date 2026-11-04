import { StyleSheet, View } from 'react-native';
import { Button } from '../../controls/button/Button';
import type { IconName } from '../../icon/icons';
import { spacing } from '../../theme';

/** Navrhovaná odpověď: věta, kterou bys Báře řekl, a ikona před ní („Zavolám mu sám.“). */
export type SuggestedReply = { readonly label: string; readonly icon?: IconName };

type Props = {
  replies: readonly SuggestedReply[];
  /** Ťuknutí na odpověď; obrazovka ji pošle Báře a ukáže jako tvoji bublinu. */
  onReply: (reply: SuggestedReply) => void;
  /** Dokud odpověď nejde poslat (třeba už odchází), ťuknutí nic neudělá. */
  disabled?: boolean;
};

/**
 * Navrhované odpovědi pod větou Báry (návrh „Navrhovaná odpověď“): bílé bubliny čekající na
 * ťuknutí, zarovnané doprava jako tvoje zprávy a zalomené do řádků. Každá je tlačítko
 * `reply` z registru tlačítek.
 */
export function SuggestedReplies({ replies, onReply, disabled = false }: Props) {
  return (
    <View style={styles.replies}>
      {replies.map((reply) => (
        <Button key={reply.label} variant="reply" label={reply.label} icon={reply.icon} disabled={disabled} onPress={() => onReply(reply)} />
      ))}
    </View>
  );
}

const styles = StyleSheet.create({
  replies: { flexDirection: 'row', flexWrap: 'wrap', justifyContent: 'flex-end', gap: spacing.s },
});
