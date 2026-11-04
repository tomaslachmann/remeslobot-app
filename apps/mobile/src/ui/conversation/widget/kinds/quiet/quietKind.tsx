import { StyleSheet, Text } from 'react-native';
import { colors, radii, spacing, typography } from '../../../../theme';
import type { WidgetKind } from '../../widgetKind';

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
  frame: { backgroundColor: colors.fill.surfaceSoft, borderRadius: radii.bubble, padding: spacing.ml },
  radius: radii.bubble,
  Body: QuietBody,
};

const styles = StyleSheet.create({ text: { ...typography.message, color: colors.text.ink } });
