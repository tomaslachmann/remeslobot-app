import { Pressable, StyleSheet, Text, View } from 'react-native';
import { useAnnouncement } from '@/ui/accessibility/useAnnouncement';
import { Icon } from '@/ui/icon/Icon';
import { colors, minimumTouchTarget, radii, spacing, stripSizes, textColorStyle, typography } from '@/ui/theme';
import { stripKinds, type StripKindName } from './stripKinds';
import { CHROME_MAX_FONT_SCALE } from '@/ui/accessibility/useLargeText';

/** Odkaz na konci proužku (návrh 26b, „Ukončit“): text, co čtečka řekne místo něj, a jestli jde ťuknout. */
export type StripAction = { label: string; accessibilityLabel?: string; hint?: string; disabled?: boolean; onPress: () => void };

type Props = { kind: StripKindName; message: string; action?: StripAction };

/**
 * Proužek s informací (návrh „Stavy a odznaky“), např. „Nejsi online. Ukazuju poslední
 * stav.“ Celá věta, žádné zkracování. Upozornění čtečka ohlásí, jakmile se objeví. Na konci může
 * mít jeden odkaz (`action`); vypnutý odkaz je vidět, ale nic nepustí.
 */
export function InfoStrip({ kind, message, action }: Props) {
  const look = stripKinds[kind];

  useAnnouncement(look.announce ? message : null);

  return (
    <View style={[styles.strip, { backgroundColor: look.background }]}>
      <Icon name={look.icon} size={stripSizes.iconSize} tint={look.tint} />
      <Text maxFontSizeMultiplier={CHROME_MAX_FONT_SCALE} style={styles.message}>{message}</Text>
      {action ? (
        <Pressable
          accessibilityRole="button"
          accessibilityLabel={action.accessibilityLabel ?? action.label}
          accessibilityHint={action.hint}
          accessibilityState={{ disabled: action.disabled === true }}
          disabled={action.disabled}
          onPress={action.onPress}
          style={styles.action}
        >
          <Text maxFontSizeMultiplier={CHROME_MAX_FONT_SCALE} style={[styles.actionLabel, action.disabled && styles.actionDisabled]}>{action.label}</Text>
        </Pressable>
      ) : null}
    </View>
  );
}

const styles = StyleSheet.create({
  strip: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: spacing.sm,
    paddingVertical: spacing.sm,
    paddingHorizontal: spacing.m,
    borderRadius: radii.field,
  },
  message: { ...typography.footnote, flex: 1, ...textColorStyle(colors.text.inkSoft) },
  action: { minHeight: minimumTouchTarget, justifyContent: 'center', marginVertical: -spacing.sm },
  actionLabel: { ...typography.calloutStrong, ...textColorStyle(colors.text.ink), textDecorationLine: 'underline' },
  actionDisabled: { opacity: 0.4 },
});
