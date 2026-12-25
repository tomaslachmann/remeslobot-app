import { useState } from 'react';
import { StyleSheet, Text, View } from 'react-native';
import { IconButton } from '@/ui/controls/iconButton/IconButton';
import { colors, spacing, textColorStyle, typography } from '@/ui/theme';
import { Button } from './Button';

type Menu = {
  readonly explanation: string;
  readonly choices: readonly { readonly label: string; readonly onPress: () => void }[];
};

export type Approval = { readonly label: string; readonly onPress: () => void; readonly disabled?: boolean; readonly busy?: boolean; readonly accessibilityHint?: string | undefined; readonly menu?: Menu };

export function ApprovalButton({ menu, ...button }: Approval) {
  const [expanded, setExpanded] = useState(false);
  if (!menu) return <Button {...button} />;

  const disabled = Boolean(button.disabled || button.busy);
  return (
    <View style={styles.group}>
      <View style={styles.row}>
        <View style={styles.main}>
          <Button {...button} />
        </View>
        <IconButton kind="approvalOptions" disabled={disabled} expanded={expanded} onPress={() => setExpanded(!expanded)} />
      </View>
      {expanded ? (
        <View style={styles.group}>
          <Text style={styles.note}>{menu.explanation}</Text>
          {menu.choices.map((choice) => (
            <Button key={choice.label} variant="secondary" disabled={disabled} {...choice} />
          ))}
        </View>
      ) : null}
    </View>
  );
}

const styles = StyleSheet.create({
  group: { gap: spacing.s },
  row: { flexDirection: 'row', alignItems: 'center', gap: spacing.xs },
  main: { flex: 1 },
  note: { ...typography.footnote, ...textColorStyle(colors.text.inkSoft) },
});
