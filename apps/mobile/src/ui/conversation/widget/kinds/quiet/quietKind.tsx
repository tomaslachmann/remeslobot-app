import { StyleSheet, Text } from 'react-native';
import { colors, radii, spacing, typography } from '@/ui/theme';
import type { WidgetKind } from '@/ui/conversation/widget/widgetKind';

/** Obsah tiché varianty: jedna věta Báry („Dvořákovi jsem psala o koupelně, správně je podlaha.“). */
export type QuietContent = { readonly text: string };

function QuietBody({ text }: QuietContent) {
  return <Text style={styles.text}>{text}</Text>;
}

/**
 * Tichá varianta (návrh „Varianta · tichá“: oprava, poznámka): šedý podklad bez linky a stínu,
 * nic neschvaluje.
 */
export const quietKind: WidgetKind<QuietContent> = {
  frame: { backgroundColor: colors.fill.surfaceSoft, padding: spacing.ml },
  radius: radii.panel,
  Body: QuietBody,
};

const styles = StyleSheet.create({ text: { ...typography.remark, color: colors.text.ink } });
