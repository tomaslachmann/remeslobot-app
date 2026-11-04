import { StyleSheet, View } from 'react-native';
import { IconButton } from '../../../controls/iconButton/IconButton';
import { barSizes } from '../../../theme';
import type { AskBarInput } from '../../askBarProps';
import { AskField } from '../../field/AskField';
import { askFieldLook } from '../../field/askFieldLooks';

/**
 * Lišta v klidu (návrh „Lišta · klid“) a když píšeš (12a „Píšeš“): pole 52 a mikrofon 52,
 * vždy stejná, pod palcem a v rukavicích. Stisk mikrofonu začne nahrávání (#282).
 */
export function IdleBar({ text, onMicrophonePress, disabled, ...field }: AskBarInput) {
  const look = askFieldLook(text);

  return (
    <View style={styles.row}>
      <AskField {...field} text={text} disabled={disabled} look={look} />
      <IconButton kind={look.microphone} onPress={onMicrophonePress} disabled={disabled} />
    </View>
  );
}

const styles = StyleSheet.create({ row: { flexDirection: 'row', alignItems: 'center', gap: barSizes.gap } });
