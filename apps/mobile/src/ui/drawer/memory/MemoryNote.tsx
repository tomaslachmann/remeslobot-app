import { StyleSheet, Text, View } from 'react-native';
import { colors, typography } from '../../theme';

type Props = {
  /** Co si Bára pamatuje, jak to řekla nebo zapsala („Zvonit dvakrát, mají psa.“). */
  text: string;
  /** Kdo to řekl a kdy („řekl jsi 12. 3. 2024“). */
  origin: string;
};

/**
 * Paměť Báry (návrh „Co si pamatuju“, `CONTEXT.md` Paměť): věta a pod ní vždy původ. Bez
 * ikon a bez rámečku, čte se jako zápisník. Čtečka přečte větu i původ jako jeden celek.
 */
export function MemoryNote({ text, origin }: Props) {
  return (
    <View accessible accessibilityLabel={`${text} ${origin}`}>
      <Text style={styles.text}>{text}</Text>
      <Text style={styles.origin}>{origin}</Text>
    </View>
  );
}

const styles = StyleSheet.create({
  text: { ...typography.subhead, color: colors.text.ink },
  origin: { ...typography.origin, color: colors.text.gray },
});
