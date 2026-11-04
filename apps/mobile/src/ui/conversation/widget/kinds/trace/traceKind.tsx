import { StyleSheet, Text, View } from 'react-native';
import { Button } from '../../../../controls/button/Button';
import { Icon } from '../../../../icon/Icon';
import { colors, radii, spacing, typography, widgetSizes } from '../../../../theme';
import type { WidgetKind } from '../../widgetKind';

/**
 * Obsah stopy: co se stalo („Svoboda · faktura vystavena“) a vrácení. Jestli jde věc ještě
 * vrátit, rozhoduje obrazovka podle kroku (vrátit jde jen to, co nedošlo k zákazníkovi); bez
 * `onUndo` stopa „Vrátit“ nemá.
 */
export type TraceContent = { readonly text: string; readonly onUndo?: () => void };

function TraceBody({ text, onUndo }: TraceContent) {
  return (
    <View style={styles.row}>
      <Icon name="checkCircle" size={widgetSizes.traceIconSize} tint={colors.status.done.foreground} />
      <Text style={styles.text}>{text}</Text>
      {onUndo ? <Button variant="link" size="S" label="Vrátit" onPress={onUndo} /> : null}
    </View>
  );
}

/**
 * Stopa (návrh „Stopa“): potvrzení, které po schválení zůstane v rozhovoru, s pojistkou
 * „Vrátit“ po ruce.
 */
export const traceKind: WidgetKind<TraceContent> = {
  frame: { backgroundColor: colors.fill.surfaceSoft, borderRadius: radii.field, paddingVertical: spacing.sm, paddingHorizontal: spacing.m },
  radius: radii.field,
  Body: TraceBody,
};

const styles = StyleSheet.create({
  row: { flexDirection: 'row', alignItems: 'center', gap: spacing.sm },
  text: { ...typography.footnote, flex: 1, color: colors.text.ink },
});
