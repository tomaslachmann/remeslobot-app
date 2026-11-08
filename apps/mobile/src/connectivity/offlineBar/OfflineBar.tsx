import { StyleSheet, View } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';
import { offlineMessage } from '@/connectivity/offlineTexts';
import { useOnline } from '@/connectivity/useOnline';
import { InfoStrip } from '@/ui/status/strip/InfoStrip';
import { colors, spacing } from '@/ui/theme';

/** Lišta „nejsi online“ jednou pro celou aplikaci; v kořenovém layoutu nad všemi obrazovkami. */
export function OfflineBar() {
  return useOnline() ? null : <OfflineNotice />;
}

/** Podoba lišty: proužek z návrhu (27d) pod stavovým řádkem. */
export function OfflineNotice() {
  const { top } = useSafeAreaInsets();

  return (
    <View style={[styles.bar, { paddingTop: top }]}>
      <InfoStrip kind="warning" message={offlineMessage} />
    </View>
  );
}

const styles = StyleSheet.create({
  bar: { paddingHorizontal: spacing.l, paddingBottom: spacing.xxs, backgroundColor: colors.fill.paper },
});
