import { StyleSheet, Text, View } from 'react-native';
import { IconButton } from '@/ui/controls/iconButton/IconButton';
import { barSizes, colors, typography } from '@/ui/theme';
import type { AskBarInput } from '@/ui/bar/askBarProps';
import { VoiceFrame } from '@/ui/bar/voice/frame/VoiceFrame';
import { Waveform } from '@/ui/bar/voice/wave/Waveform';
import { formatElapsed } from './formatElapsed';

/**
 * 2 · Hlasitost (návrh „Hlas · nahrávání“): vlnka v barvách koule a čas nahrávání, vlevo
 * zrušení, vpravo šipka Odeslat.
 */
export function LevelBar({ level = 0, elapsedSeconds = 0, onCancelRecording, onSend, disabled }: AskBarInput) {
  return (
    <View style={styles.row}>
      <IconButton kind="close" accessibilityLabel="Zrušit nahrávání" onPress={onCancelRecording} disabled={disabled} />
      <VoiceFrame>
        <Waveform level={level} />
        <Text style={styles.time}>{formatElapsed(elapsedSeconds)}</Text>
      </VoiceFrame>
      <IconButton kind="send" onPress={onSend} disabled={disabled} />
    </View>
  );
}

const styles = StyleSheet.create({
  row: { flexDirection: 'row', alignItems: 'center', gap: barSizes.voiceGap },
  time: { ...typography.choice, color: colors.text.gray },
});
