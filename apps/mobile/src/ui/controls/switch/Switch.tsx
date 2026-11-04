import { Switch as NativeSwitch, StyleSheet } from 'react-native';
import { colors } from '../../theme';
import { ToggleRow } from '../toggleRow/ToggleRow';

type Props = { label: string; value: boolean; disabled?: boolean; onToggle: () => void };

/**
 * Přepínač s textem přes celou šířku řádku (návrh „Zaškrtávátko · přepínač“): systémový
 * přepínač 51 × 31 s dráhou z tokenů, zapnutý inkoust, vypnutý šedá dráha. Ťuká se na celý
 * řádek; čtečka čte řádek, samotný přepínač je pro ni skrytý, ať nezazní dvakrát.
 */
export function Switch({ label, value, disabled = false, onToggle }: Props) {
  return (
    <ToggleRow
      role="switch"
      label={label}
      checked={value}
      disabled={disabled}
      onToggle={onToggle}
      trailing={
        <NativeSwitch
          accessibilityElementsHidden
          importantForAccessibility="no-hide-descendants"
          value={value}
          disabled={disabled}
          onValueChange={onToggle}
          trackColor={{ false: colors.fill.track, true: colors.fill.ink }}
          ios_backgroundColor={colors.fill.track}
          thumbColor={colors.fill.paper}
          style={styles.switch}
        />
      }
    />
  );
}

const styles = StyleSheet.create({ switch: { flexShrink: 0 } });
