import { ActivityIndicator, StyleSheet, View } from 'react-native';
import { Button } from '@/ui/controls/button/Button';
import { InfoStrip } from '@/ui/status/strip/InfoStrip';
import { colors, spacing } from '@/ui/theme';
import { drawerTexts } from '../drawerTexts';
import type { DrawerState } from '../source/useDrawer';

/** Stav jednoho čtení šuplíku: vstupu, celého šuplíku i výpisu přihrádky. */
export type ReadState = {
  /** Už je co ukázat; načítání ani chyba pak data nenahrazují. */
  readonly loaded: boolean;
  readonly loading: boolean;
  readonly failure: string | null;
  readonly retry: () => void;
  /** Nabídnout „Zkusit znovu“? Ne, když opakování neúspěch nespraví (záznam neexistuje, bez přístupu); chybí-li, ano. */
  readonly retryable?: boolean | undefined;
  /** Co o načítání řekne čtečka. */
  readonly loadingLabel: string;
};

/**
 * Co obrazovka šuplíku říká o čtení, stejně na vstupu, v celém šuplíku i v přihrádce: neúspěch
 * větou a „Zkusit znovu“, a dokud žádná data nejsou, že se načítá. Nad načtenými daty bez chyby
 * nekreslí nic.
 */
export function ReadStatus({ loaded, loading, failure, retry, retryable = true, loadingLabel }: ReadState) {
  if (failure !== null) {
    return (
      <View style={styles.failure}>
        <InfoStrip kind="warning" message={failure} />
        {retryable ? <Button label={drawerTexts.retry} variant="secondary" size="S" busy={loading} onPress={retry} /> : null}
      </View>
    );
  }

  return !loaded && loading ? (
    <View style={styles.loading}>
      <ActivityIndicator accessibilityLabel={loadingLabel} color={colors.text.ink} size="large" />
    </View>
  ) : null;
}

/** Stav čtení vstupu do šuplíku (`useDrawer`). */
export function DrawerStatus({ state: { drawer, loading, failure, retry } }: { state: DrawerState }) {
  return <ReadStatus loaded={drawer !== null} loading={loading} failure={failure} retry={retry} loadingLabel={drawerTexts.loading} />;
}

const styles = StyleSheet.create({
  failure: { gap: spacing.s, alignItems: 'flex-start' },
  loading: { alignItems: 'center', paddingVertical: spacing.xxl },
});
