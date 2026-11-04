import { StyleSheet, Text, View } from 'react-native';
import { colors, spacing, textColorStyle, typography } from '../../../../theme';
import type { BubbleLabelProps } from '../bubbleForm';

/**
 * Popisek nad bublinou v místnosti (obrazovky 9a, 17a–c, 30d): značka, mluvčí v jeho barvě
 * a za ním kanál a čas („Horáková · SMS · 11:40“, „Bára · AI za tebe · 11:42“). Značku čtečka
 * nečte, podpis přečte bublina celá.
 */
export function RoomLabel({ signature, details }: BubbleLabelProps) {
  return (
    <View style={styles.label}>
      <View accessibilityElementsHidden importantForAccessibility="no-hide-descendants">
        {signature.mark}
      </View>
      <Text style={styles.text}>
        <Text style={textColorStyle(signature.tint)}>{signature.speaker.join(' · ')}</Text>
        {details.map((detail) => ` · ${detail}`).join('')}
      </Text>
    </View>
  );
}

const styles = StyleSheet.create({
  label: { flexDirection: 'row', alignItems: 'center', gap: spacing.xs, paddingHorizontal: spacing.xxs },
  text: { ...typography.caption, color: colors.text.inkSoft },
});
