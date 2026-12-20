import { StyleSheet, View } from 'react-native';
import { colors, radii, switchSizes } from '@/ui/theme';
import { ToggleRow } from '@/ui/controls/toggleRow/ToggleRow';
import { switchLook } from './switchLooks';

type Props = { label: string; hint?: string; value: boolean; disabled?: boolean; onToggle: () => void };

/**
 * Přepínač s textem přes celou šířku řádku (návrh „Zaškrtávátko · přepínač“): vlastní dráha
 * 51 × 31 s jezdcem 27 z tokenů, stejná na iOS i Androidu. Ťuká se na celý řádek a čtečka
 * ho čte jako jeden přepínač s textem a stavem; dráha je jen kresba.
 */
export function Switch({ label, hint, value, disabled = false, onToggle }: Props) {
  const look = switchLook(value);

  return (
    <ToggleRow
      role="switch"
      label={label}
      {...(hint === undefined ? {} : { hint })}
      checked={value}
      disabled={disabled}
      onToggle={onToggle}
      trailing={
        <View style={[styles.track, { backgroundColor: look.track, justifyContent: look.thumbSide }]}>
          <View style={[styles.thumb, { boxShadow: look.thumbShadow }]} />
        </View>
      }
    />
  );
}

const styles = StyleSheet.create({
  track: {
    width: switchSizes.width,
    height: switchSizes.height,
    padding: switchSizes.padding,
    borderRadius: radii.pill,
    flexDirection: 'row',
    flexShrink: 0,
  },
  thumb: { width: switchSizes.thumb, height: switchSizes.thumb, borderRadius: radii.pill, backgroundColor: colors.fill.paper },
});
