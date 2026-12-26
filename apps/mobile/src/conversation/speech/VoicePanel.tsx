import { Pressable, StyleSheet, Text, View } from 'react-native';
import { useAnnouncement } from '@/ui/accessibility/useAnnouncement';
import { Icon } from '@/ui/icon/Icon';
import { Orb } from '@/ui/identity/orb/Orb';
import { colors, minimumTouchTarget, radii, spacing, textColorStyle, typography } from '@/ui/theme';
import type { Playback } from './speechPlayer';

export const speechTexts = {
  readAloud: 'Přečíst nahlas',
  stop: 'Zastavit čtení',
  failed: 'Hlas teď nejde přehrát.',
  close: 'Zavřít',
} as const;

type Props = { state: Playback; stop: () => void };

/** Zůstává u lišty i po odrolování věty. Pohyb koule respektuje omezení pohybu v telefonu. */
export function VoicePanel({ state, stop }: Props) {
  const failed = state === 'failed';
  useAnnouncement(failed ? speechTexts.failed : null);
  if (state === 'idle') return null;

  return (
    <View style={styles.panel}>
      <View style={styles.content}>
        {failed ? <Text style={styles.failure}>{speechTexts.failed}</Text> : <Orb size="listening" state={state === 'loading' ? 'thinking' : 'speaking'} />}
      </View>
      <Pressable accessibilityRole="button" accessibilityLabel={failed ? speechTexts.close : speechTexts.stop} onPress={stop} style={styles.stop}>
        <Icon name={failed ? 'close' : 'stop'} size={spacing.xl} tint={colors.text.onInk} />
      </Pressable>
    </View>
  );
}

const styles = StyleSheet.create({
  panel: { flexDirection: 'row', alignItems: 'center', backgroundColor: colors.fill.surface, borderRadius: radii.drawerTile, padding: spacing.l, gap: spacing.s },
  content: { flex: 1 },
  stop: { backgroundColor: colors.fill.ink, width: minimumTouchTarget, height: minimumTouchTarget, borderRadius: radii.pill, alignItems: 'center', justifyContent: 'center' },
  failure: { ...typography.callout, ...textColorStyle(colors.text.ink) },
});
