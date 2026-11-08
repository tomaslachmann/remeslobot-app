import { ActivityIndicator, StyleSheet, View } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { colors } from '@/ui/theme';

/** Obrazovka, která čeká na data ze serveru: jen indikátor, bez nadpisu a hlášek. */
export function Loading() {
  return (
    <SafeAreaView style={styles.safe}>
      <View style={styles.center}>
        <ActivityIndicator accessibilityLabel="Načítám" color={colors.text.ink} size="large" />
      </View>
    </SafeAreaView>
  );
}

const styles = StyleSheet.create({
  safe: { flex: 1, backgroundColor: colors.fill.paper },
  center: { flex: 1, alignItems: 'center', justifyContent: 'center' },
});
