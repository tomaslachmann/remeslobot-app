import { StyleSheet, Text, View } from 'react-native';
import { Icon } from '../../../icon/Icon';
import { bubbleSizes, colors, spacing, typography } from '../../../theme';
import { voiceNote, type Voice } from './voiceText';

/** Šedá poznámka nad bublinou s vlnkou: zpráva přišla hlasem, případně jak dlouhá byla nahrávka. */
export function VoiceNote({ voice }: { voice: Voice }) {
  return (
    <View style={styles.note}>
      <Icon name="waveform" size={bubbleSizes.noteIconSize} tint={colors.text.gray} />
      <Text style={styles.text}>{voiceNote(voice)}</Text>
    </View>
  );
}

const styles = StyleSheet.create({
  note: { flexDirection: 'row', alignItems: 'center', gap: spacing.xxs },
  text: { ...typography.note, color: colors.text.gray },
});
