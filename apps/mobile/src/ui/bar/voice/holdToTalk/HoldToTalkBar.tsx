import { StyleSheet, View } from 'react-native';
import { Icon } from '@/ui/icon/Icon';
import { Orb } from '@/ui/identity/orb/Orb';
import { barSizes, colors, glyphShadow, orbSizes } from '@/ui/theme';
import type { AskBarInput } from '@/ui/bar/askBarProps';
import { Pulse } from '@/ui/bar/voice/pulse/Pulse';
import { CancelHint } from './CancelHint';
import { LockButton } from './LockButton';

/**
 * 3 · Drž a mluv (návrh „Hlas · nahrávání“): podržený mikrofon je vysílačka. Pod prstem je
 * velká koule s mikrofonem (se stínem, ať je bílý mikrofon vidět i na světlé části koule),
 * nad ní zámek, vlevo zrušení. Gesta (pustit, táhnout doleva,
 * nahoru) řeší #282; zrušit i zamknout jdou i viditelnými tlačítky.
 */
export function HoldToTalkBar({ onCancelRecording, onLockRecording, disabled }: AskBarInput) {
  return (
    <View style={styles.column}>
      <LockButton onPress={onLockRecording} disabled={disabled} />
      <View style={styles.row}>
        <CancelHint onPress={onCancelRecording} disabled={disabled} />
        <View accessibilityElementsHidden importantForAccessibility="no-hide-descendants" style={styles.holding}>
          <Pulse kind="fill" />
          <Orb size="holding" state="holding" />
          <View style={styles.microphone}>
            <Icon name="microphone" size={barSizes.holdingMicSize} tint={colors.text.onInk} />
          </View>
        </View>
      </View>
    </View>
  );
}

const styles = StyleSheet.create({
  column: { alignItems: 'flex-end', gap: barSizes.gap },
  row: { alignSelf: 'stretch', flexDirection: 'row', alignItems: 'center', gap: barSizes.gap },
  holding: {
    width: orbSizes.holding,
    height: orbSizes.holding,
    marginTop: barSizes.holdingOverhang.top,
    marginEnd: barSizes.holdingOverhang.end,
    marginBottom: barSizes.holdingOverhang.bottom,
  },
  microphone: { ...StyleSheet.absoluteFill, alignItems: 'center', justifyContent: 'center', ...glyphShadow },
});
