import { StyleSheet, TextInput, View } from 'react-native';
import { frameStyle } from '@/ui/controls/frame/frameStyle';
import { IconButton } from '@/ui/controls/iconButton/IconButton';
import { barSizes, colors, placeholderColorProps, radii } from '@/ui/theme';
import type { AskBarInput } from '@/ui/bar/askBarProps';
import { askBarKinds } from '@/ui/bar/kinds/askBarKinds';
import type { AskFieldLook } from './askFieldLooks';
import { hasText } from './hasText';

type Props = Pick<AskBarInput, 'kind' | 'text' | 'onChangeText' | 'onSend' | 'disabled' | 'sendDisabled'> & { look: AskFieldLook };

/**
 * Pole lišty 52: začátek podle druhu (klávesnice, nebo malá koule), nápověda a napsaný text.
 * Když píšeš, je v poli šipka Odeslat; odeslat jde i klávesou Odeslat. Kurzor je inkoustem
 * jako v `TextField`, ne Žárem (rozhodnutí manažera k #426 podle Q9).
 */
export function AskField({ kind, text, onChangeText, onSend, disabled = false, sendDisabled = false, look }: Props) {
  const { placeholder, Leading, paddingStart } = askBarKinds[kind];
  const send = () => hasText(text) && !sendDisabled && onSend();

  return (
    <View style={[styles.field, frameStyle(look, { start: paddingStart, end: look.paddingEnd })]}>
      <Leading />
      <TextInput
        accessibilityLabel={placeholder}
        accessibilityState={{ disabled }}
        editable={!disabled}
        placeholder={placeholder}
        {...placeholderColorProps(look.placeholder)}
        value={text}
        onChangeText={onChangeText}
        onSubmitEditing={send}
        returnKeyType="send"
        submitBehavior="submit"
        selectionColor={colors.line.strong}
        cursorColor={colors.line.strong}
        style={[styles.input, look.font]}
      />
      {look.sends ? <IconButton kind="sendInline" onPress={onSend} disabled={disabled || sendDisabled} /> : null}
    </View>
  );
}

const styles = StyleSheet.create({
  field: { flex: 1, minWidth: 0, height: barSizes.height, borderRadius: radii.pill, flexDirection: 'row', alignItems: 'center', gap: barSizes.gap },
  input: { flex: 1, minWidth: 0, padding: 0, color: colors.text.ink },
});
