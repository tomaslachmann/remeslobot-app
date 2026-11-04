import { StyleSheet, View } from 'react-native';
import { IconButton } from '../../../controls/iconButton/IconButton';
import { Orb } from '../../../identity/orb/Orb';
import { barSizes } from '../../../theme';
import type { AskBarInput } from '../../askBarProps';
import { VoiceFrame } from '../frame/VoiceFrame';
import { Pulse } from '../pulse/Pulse';
import { TranscriptLine } from '../transcript/TranscriptLine';

const silence = { settled: '', tentative: '' };

/**
 * 1 · Poslouchám (návrh „Hlas · nahrávání“): koule vyletí nad lištu a dýchá, kolem ní se šíří
 * kruh a v liště se píše živý přepis. Šipka odešle hned; odeslání po 1,5 s ticha řeší #282.
 */
export function ListeningBar({ transcript = silence, onSend, disabled }: AskBarInput) {
  return (
    <View style={styles.column}>
      <View accessibilityElementsHidden importantForAccessibility="no-hide-descendants">
        <Pulse kind="line" />
        <Orb size="listening" state="hearing" />
      </View>
      <View style={styles.row}>
        <VoiceFrame>
          <TranscriptLine transcript={transcript} />
        </VoiceFrame>
        <IconButton kind="send" onPress={onSend} disabled={disabled} />
      </View>
    </View>
  );
}

const styles = StyleSheet.create({
  column: { alignItems: 'center', gap: barSizes.orbGap },
  row: { alignSelf: 'stretch', flexDirection: 'row', alignItems: 'center', gap: barSizes.voiceGap },
});
