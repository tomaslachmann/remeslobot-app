import { StyleSheet, View } from 'react-native';
import { progressAccessibilityValue, progressKinds, progressShare, type ProgressKindName } from './progressKinds';

type Props = {
  kind: ProgressKindName;
  /** Hotová část v libovolných jednotkách (kroky, koruny). */
  done: number;
  total: number;
  /** Co průběh měří, pro čtečku („Zaplaceno z nabídky“). */
  label: string;
};

/**
 * Průběh (návrh „Stavy a odznaky“): hotová část inkoustem, zbytek šedě. Čtečka přečte
 * popisek a hodnotu.
 */
export function Progress({ kind, done, total, label }: Props) {
  const look = progressKinds[kind];
  const share = progressShare(done, total);

  return (
    <View
      accessible
      accessibilityRole="progressbar"
      accessibilityLabel={label}
      accessibilityValue={progressAccessibilityValue(done, total)}
      style={[styles.bar, { height: look.height, borderRadius: look.height / 2, gap: share > 0 && share < 1 ? look.gap : 0, backgroundColor: look.track }]}
    >
      <View style={{ flex: share, borderRadius: look.valueRadius, backgroundColor: look.value }} />
      <View style={{ flex: 1 - share, backgroundColor: look.rest }} />
    </View>
  );
}

const styles = StyleSheet.create({ bar: { flexDirection: 'row', overflow: 'hidden' } });
