import { Pressable, StyleSheet, Text, View } from 'react-native';
import { Icon } from '@/ui/icon/Icon';
import { Orb } from '@/ui/identity/orb/Orb';
import { colors, minimumTouchTarget, radii, spacing, textColorStyle, typography } from '@/ui/theme';
import type { Playback } from './speechPlayer';

type Props = { state: Playback; stop: () => void; mute: () => void };

/** Zůstává u lišty i po odrolování věty. Pohyb koule respektuje omezení pohybu v telefonu. */
export function VoicePanel({ state, stop, mute }: Props) {
  if (state === 'idle') return null;
  const failed = state === 'failed';
  return (
    <View style={styles.panel}>
      {failed ? <Text style={styles.failure}>Hlas teď nejde přehrát.</Text> : (
        <>
          <Pressable accessibilityRole="button" accessibilityLabel="Vypnout hlas" onPress={mute} style={styles.side}>
            <Text style={styles.label}>Vypnout</Text>
          </Pressable>
          <Orb size="listening" state={state === 'loading' ? 'thinking' : 'speaking'} />
        </>
      )}
      <View style={styles.right}>
        <Pressable accessibilityRole="button" accessibilityLabel={failed ? 'Zavřít' : 'Zastavit čtení'} onPress={stop} style={styles.stop}>
          <Icon name={failed ? 'close' : 'stop'} size={spacing.xl} tint={colors.text.onInk} />
        </Pressable>
      </View>
    </View>
  );
}

const styles = StyleSheet.create({
  panel: { flexDirection: 'row', alignItems: 'center', backgroundColor: colors.fill.surface, borderRadius: radii.drawerTile, padding: spacing.l, gap: spacing.s },
  side: { flex: 1, minHeight: minimumTouchTarget, justifyContent: 'center' },
  label: { ...typography.callout, ...textColorStyle(colors.text.ink) },
  right: { flex: 1, alignItems: 'flex-end' },
  stop: { backgroundColor: colors.fill.ink, width: minimumTouchTarget, height: minimumTouchTarget, borderRadius: radii.pill, alignItems: 'center', justifyContent: 'center' },
  failure: { flex: 3, ...typography.callout, ...textColorStyle(colors.text.ink) },
});
