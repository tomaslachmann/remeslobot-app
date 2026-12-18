import { StyleSheet, View } from 'react-native';
import type { OrbState } from '@/ui/identity/orb/orbStates';
import { BaraPresence } from '@/ui/identity/presence/BaraPresence';
import { spacing } from '@/ui/theme';
import { HeaderPill, type HeaderPillAction } from '@/ui/headers/pill/HeaderPill';

type Props = {
  /** Co Bára právě dělá; koule ho podtrhne a slovo ho řekne. */
  baraState: OrbState;
  /** Pilulka vpravo: Šuplík, nebo Zpět. */
  action: HeaderPillAction;
  /** Podtitul místo slova „mlčí“, když Bára mlčí (návrh 26b: „jsi pryč do pátku“). */
  subtitle?: string;
};

/**
 * Hlavička rozhovoru (návrh „Vstup a hlavička“): nahoře jen Bára a pilulka Šuplík nebo Zpět.
 * Stojí nad aurou obrazovky, vlastní pozadí nemá. Bára je `BaraPresence` z #424, takže stav
 * má vždy slovo (8b, pravidlo 3).
 */
export function ConversationHeader({ baraState, action, subtitle }: Props) {
  return (
    <View style={styles.header}>
      <View style={styles.bara}>
        <BaraPresence state={baraState} restingWord={subtitle} />
      </View>
      <HeaderPill {...action} />
    </View>
  );
}

const styles = StyleSheet.create({
  header: { flexDirection: 'row', alignItems: 'center', gap: spacing.sm, padding: spacing.sm },
  bara: { flex: 1 },
});
