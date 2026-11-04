import { expect, it, vi } from 'vitest';
import { codeInputProps } from './codeInputProps';

it('vložený kód s mezerou dorazí celý: pole délku neuřízne, číslice vybere až `codeDigits`', () => {
  const onChange = vi.fn();
  const props = codeInputProps({ label: 'Kód z SMS', length: 6, onChange });

  props.onChangeText?.('482 913');

  expect(props.maxLength).toBeUndefined();
  expect(onChange).toHaveBeenCalledWith('482913');
});

it('pole nabídne kód z SMS a čtečka ho čte s popiskem', () => {
  expect(codeInputProps({ label: 'Kód z SMS', length: 6, onChange: () => undefined })).toMatchObject({
    accessibilityLabel: 'Kód z SMS',
    keyboardType: 'number-pad',
    textContentType: 'oneTimeCode',
    autoComplete: 'sms-otp',
  });
});
