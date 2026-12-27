import { StyleSheet, View } from 'react-native';
import { announce } from '@/ui/accessibility/useAnnouncement';
import { IconButton } from '@/ui/controls/iconButton/IconButton';
import { barSizes } from '@/ui/theme';
import type { AskBarInput } from '@/ui/bar/askBarProps';
import { AskField } from '@/ui/bar/field/AskField';
import { askFieldLook } from '@/ui/bar/field/askFieldLooks';
import { recordingAnnouncement } from '@/ui/bar/voice/recordingAnnouncement';

/**
 * Lišta v klidu (návrh „Lišta · klid“) a když píšeš (12a „Píšeš“): pole 52 a mikrofon 52,
 * vždy stejná, pod palcem a v rukavicích. Stisk mikrofonu začne nahrávání (#282). Čtečka
 * ohlásí „Poslouchám“ dřív, než mikrofon dostane volající, ať ohlášení nezazní do nahrávky.
 */
export function IdleBar({ text, onMicrophonePress, disabled, ...field }: AskBarInput) {
  const look = askFieldLook(text, field.attached);
  const startRecording = () => {
    announce(recordingAnnouncement);
    onMicrophonePress();
  };

  return (
    <View style={styles.row}>
      <AskField {...field} text={text} disabled={disabled} look={look} />
      <IconButton kind={look.microphone} onPress={startRecording} disabled={disabled} />
    </View>
  );
}

const styles = StyleSheet.create({ row: { flexDirection: 'row', alignItems: 'center', gap: barSizes.gap } });
