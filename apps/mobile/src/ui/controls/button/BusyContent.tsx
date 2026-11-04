import type { ReactNode } from 'react';
import { ActivityIndicator, StyleSheet, View } from 'react-native';
import { opacity, spacing, textColorStyle, type TextColor } from '../../theme';

type Props = {
  busy: boolean;
  tint: TextColor;
  children: ReactNode;
  /** Mezera mezi ikonou a popiskem; tlačítko značky má vlastní podle svých pravidel. */
  gap?: number;
};

/**
 * Obsah tlačítka v řádku. Při „pracuju“ zůstane obsah skrytý na svém místě (tlačítko nezmění
 * šířku) a nad ním se točí indikátor v barvě popisku. Sdílí ho naše tlačítko i tlačítka
 * poskytovatelů přihlášení.
 */
export function BusyContent({ busy, tint, children, gap = spacing.s }: Props) {
  return (
    <>
      <View style={[styles.content, { gap }, busy && styles.hidden]}>{children}</View>
      {busy ? <ActivityIndicator style={StyleSheet.absoluteFill} {...textColorStyle(tint)} /> : null}
    </>
  );
}

const styles = StyleSheet.create({
  content: { flexDirection: 'row', alignItems: 'center', justifyContent: 'center' },
  hidden: { opacity: opacity.hidden },
});
