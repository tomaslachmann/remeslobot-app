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

type Props = Approval & {
  /** Rozbalené bez ťuknutí; jen příběh ve Storybooku. */
  readonly testOnly_expanded?: boolean;
};

/** Schválení pod kartou; s `menu` má vpravo šipku s volbami „příště se neptat“ (#489). Proč nejde, říká i šipka a volby. */
export function ApprovalButton({ menu, testOnly_expanded = false, ...button }: Props) {
  const [expanded, setExpanded] = useState(testOnly_expanded);
  if (!menu) return <Button {...button} />;

  const disabled = Boolean(button.disabled || button.busy);
  return (
    <View style={styles.group}>
      <View style={styles.row}>
        <View style={styles.main}>
          <Button {...button} />
        </View>
        <IconButton kind="approvalOptions" disabled={disabled} expanded={expanded} accessibilityHint={button.accessibilityHint} onPress={() => setExpanded(!expanded)} />
      </View>
      {expanded ? (
        <View style={styles.group}>
          <Text style={styles.note}>{menu.explanation}</Text>
          {menu.choices.map((choice) => (
            <Button key={choice.label} variant="secondary" disabled={disabled} accessibilityHint={button.accessibilityHint} {...choice} />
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
