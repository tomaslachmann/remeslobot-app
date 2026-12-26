import { Fragment } from 'react';
import { StyleSheet, Text, View } from 'react-native';
import { Icon } from '@/ui/icon/Icon';
import { bubbleSizes, colors, spacing, textColorStyle, typography } from '@/ui/theme';
import type { BubbleLabelProps } from '@/ui/conversation/bubble/forms/bubbleForm';

/**
 * Popisek nad bublinou v místnosti (obrazovky 9a, 17a–c, 30d): značka, mluvčí v jeho barvě
 * a za ním kanál s ikonou a čas („Horáková · SMS · 11:40“, „Bára · AI za tebe · 11:42“).
 * Značku čtečka nečte, podpis přečte bublina celá. Při velkém písmu se kusy popisku zalomí
 * na další řádek, nic se neořízne; ikona se zalomí jen spolu se svým slovem.
 */
export function RoomLabel({ signature, details }: BubbleLabelProps) {
  return (
    <View style={styles.label}>
      <View accessibilityElementsHidden importantForAccessibility="no-hide-descendants">
        {signature.mark}
      </View>
      <Text style={[styles.text, textColorStyle(signature.tint)]}>{signature.speaker.join(' · ')}</Text>
      {details.map(({ label, icon }) => (
        <Fragment key={label}>
          <Text style={styles.text}>·</Text>
          <View style={styles.detail}>
            {icon ? <Icon name={icon} size={bubbleSizes.noteIconSize} tint={colors.text.inkSoft} /> : null}
            <Text style={styles.text}>{label}</Text>
          </View>
        </Fragment>
      ))}
    </View>
  );
}

const styles = StyleSheet.create({
  label: { flexDirection: 'row', flexWrap: 'wrap', alignItems: 'center', gap: spacing.xxs, paddingHorizontal: spacing.xxs },
  detail: { flexDirection: 'row', alignItems: 'center', gap: spacing.xxs },
  text: { ...typography.caption, color: colors.text.inkSoft },
});
