import { ActivityIndicator, StyleSheet, View } from 'react-native';
import { Button } from '@/ui/controls/button/Button';
import { InfoStrip } from '@/ui/status/strip/InfoStrip';
import { colors, spacing } from '@/ui/theme';
import { drawerTexts } from '../drawerTexts';
import type { DrawerState } from '../source/useDrawer';

/**
 * Co obrazovka šuplíku říká o čtení, stejně na vstupu i v celém šuplíku: neúspěch větou a „Zkusit
 * znovu“, a dokud žádná data nejsou, že se načítá. Nad načteným šuplíkem bez chyby nekreslí nic.
 */
export function DrawerStatus({ state: { drawer, loading, failure, retry } }: { state: DrawerState }) {
  if (failure !== null) {
    return (
      <View style={styles.failure}>
        <InfoStrip kind="warning" message={failure} />
        <Button label={drawerTexts.retry} variant="secondary" size="S" busy={loading} onPress={retry} />
      </View>
    );
  }

  return drawer === null && loading ? (
    <View style={styles.loading}>
      <ActivityIndicator accessibilityLabel={drawerTexts.loading} color={colors.text.ink} size="large" />
    </View>
  ) : null;
}

const styles = StyleSheet.create({
  failure: { gap: spacing.s, alignItems: 'flex-start' },
  loading: { alignItems: 'center', paddingVertical: spacing.xxl },
});
