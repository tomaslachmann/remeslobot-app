import { describe, expect, it } from 'vitest';
import type { paths } from './schema.ts';

type SignInError = paths['/auth/{method}']['post']['responses'][422]['content']['application/json'];
type PhoneCodeError = paths['/auth/phone/code']['post']['responses'][422]['content']['application/json'];

const signIn = { code: 'consents_required', message: 'Potvrďte souhlasy.', retry_after: null } satisfies SignInError;
const phone = { code: 'invalid_phone', message: 'Neplatné číslo.' } satisfies PhoneCodeError;
const validation = { message: 'Neplatný vstup.', errors: { phone: ['Povinné.'] } } satisfies PhoneCodeError;

function reason(error: SignInError | PhoneCodeError): string | null {
  return 'code' in error ? error.code : null;
}

describe('odmítnutí v generovaném klientovi', () => {
  it('rozliší kód odmítnutí od validačních chyb', () => {
    expect(reason(signIn)).toBe('consents_required');
    expect(reason(phone)).toBe('invalid_phone');
    expect(reason(validation)).toBeNull();
  });
});
