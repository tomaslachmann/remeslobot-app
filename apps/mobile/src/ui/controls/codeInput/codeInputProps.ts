import type { TextInputProps } from 'react-native';
import { codeDigits } from './codeCells';

type CodeInputSettings = { readonly label: string; readonly length: number; readonly onChange: (code: string) => void };

/**
 * Vlastnosti skrytého pole kódu. Pole záměrně nemá `maxLength`: nativní vrstva by vložený
 * „482 913“ uřízla na „482 91“ dřív, než `codeDigits` vyhodí mezeru. Délku hlídá `codeDigits`.
 * Klávesnice s číslicemi a typ `oneTimeCode` / `sms-otp` nabídnou kód z SMS na iOS i Androidu.
 */
export function codeInputProps({ label, length, onChange }: CodeInputSettings): TextInputProps {
  return {
    accessibilityLabel: label,
    onChangeText: (text) => onChange(codeDigits(text, length)),
    keyboardType: 'number-pad',
    textContentType: 'oneTimeCode',
    autoComplete: 'sms-otp',
    caretHidden: true,
  };
}
