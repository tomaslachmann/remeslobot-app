import { StyleSheet, Text } from 'react-native';
import { colors, opacity, typography } from '../../../theme';
import type { Transcript } from '../../askBarProps';

type Props = { transcript: Transcript };

/**
 * Živý přepis na jeden řádek (návrh „1 · Poslouchám“): slova se objevují, jak je říkáš, a když
 * se nevejdou, uteče začátek. Poslední slovo je průhledné, dokud si ho Bára není jistá.
 */
export function TranscriptLine({ transcript }: Props) {
  const gap = transcript.settled !== '' && transcript.tentative !== '' ? ' ' : '';

  return (
    <Text numberOfLines={1} ellipsizeMode="head" style={styles.line}>
      {transcript.settled}
      {gap}
      <Text style={styles.tentative}>{transcript.tentative}</Text>
    </Text>
  );
}

const styles = StyleSheet.create({
  line: { ...typography.calloutStrong, flex: 1, minWidth: 0, color: colors.text.ink },
  tentative: { opacity: opacity.tentative },
});
