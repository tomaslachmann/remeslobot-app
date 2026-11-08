import { useState } from 'react';
import { StyleSheet, Text, TextInput, View, type TextInputProps } from 'react-native';
import { Icon } from '@/ui/icon/Icon';
import type { IconName } from '@/ui/icon/icons';
import { useAnnouncement } from '@/ui/accessibility/useAnnouncement';
import { colors, fieldSizes, placeholderColorProps, radii, spacing, textColorStyle, typography } from '@/ui/theme';
import { frameStyle } from '@/ui/controls/frame/frameStyle';
import { fieldAccessibility, fieldFont, fieldLooks, fieldState } from './fieldLooks';

type Props = Omit<TextInputProps, 'style'> & {
  /** Co pole chce; čte ho čtečka (pole viditelný popisek nemá, jen nápovědu uvnitř). */
  label: string;
  icon?: IconName;
  /** Text chyby pod polem; pole se zbarví a čtečka chybu přečte. */
  error?: string | null;
  /** Vyplněné pole s ověřenou hodnotou ukáže zelenou fajfku. */
  valid?: boolean;
};

/**
 * Pole z návrhu („Pole“, jen přihlášení a registrace): 56 b, ikona vlevo, stavy prázdné,
 * aktivní, vyplněné a chyba s textem pod polem. Kurzor a výběr jsou inkoustem jako obrys
 * aktivního pole: návrh je kreslí v Žáru, ale Žár smí jen koule a nahrávání (rozhodnutí Q9).
 */
export function TextField({ label, icon, error, valid = false, onFocus, onBlur, onChangeText, ...input }: Props) {
  const [focused, setFocused] = useState(false);
  const [text, setText] = useState(input.value ?? input.defaultValue ?? '');
  const value = input.value ?? text;
  const look = fieldLooks[fieldState({ focused, value, error })];
  const filled = look === fieldLooks.filled;
  useAnnouncement(error);

  return (
    <View style={styles.field}>
      <View style={[styles.frame, frameStyle(look, fieldPadding)]}>
        {icon ? <Icon name={icon} size={fieldSizes.iconSize} tint={colors.text.ink} /> : null}
        <TextInput
          {...fieldAccessibility(label, error)}
          {...placeholderColorProps(look.placeholder)}
          selectionColor={colors.line.strong}
          cursorColor={colors.line.strong}
          style={[styles.input, fieldFont(value)]}
          {...input}
          onChangeText={(next) => {
            setText(next);
            onChangeText?.(next);
          }}
          onFocus={(event) => {
            setFocused(true);
            onFocus?.(event);
          }}
          onBlur={(event) => {
            setFocused(false);
            onBlur?.(event);
          }}
        />
        {valid && filled ? <Icon name="checkCircle" size={fieldSizes.iconSize} tint={colors.status.done.foreground} /> : null}
      </View>
      {/* Chybu čtečka přečte jako nápovědu pole a ohlásí ji `useAnnouncement`; text pod polem proto není živá oblast. */}
      {error ? (
        <View style={styles.error}>
          <Icon name="warning" size={fieldSizes.errorIconSize} tint={colors.status.irreversible.foreground} />
          <Text style={[styles.errorText, textColorStyle(colors.status.irreversible.foreground)]}>{error}</Text>
        </View>
      ) : null}
    </View>
  );
}

/** Odsazení obsahu od okraje pole; silnější okraj aktivního pole v něm započte `frameStyle`. */
const fieldPadding = { horizontal: spacing.l };

const styles = StyleSheet.create({
  field: { gap: spacing.xs },
  frame: {
    minHeight: fieldSizes.height,
    borderRadius: radii.field,
    flexDirection: 'row',
    alignItems: 'center',
    gap: spacing.sm,
  },
  input: { flex: 1, alignSelf: 'stretch', color: colors.text.ink },
  error: { flexDirection: 'row', alignItems: 'center', gap: spacing.xs },
  errorText: { ...typography.footnote, flex: 1 },
});
