import { describe, expect, it } from 'vitest';
import type { components, paths } from './schema.ts';

type Rejection = components['schemas']['Rejection'];
type SignInError = paths['/auth/{method}']['post']['responses'][422]['content']['application/json'];
type PhoneCodeError = paths['/auth/phone/code']['post']['responses'][422]['content']['application/json'];
type DetailsConflict = paths['/companies/{company}/details']['put']['responses'][409]['content']['application/json'];
type NonceLimited = paths['/auth/nonce']['post']['responses'][429];

type Same<A, B> = (<T>() => T extends A ? 1 : 2) extends <T>() => T extends B ? 1 : 2 ? true : false;

const signIn = { code: 'consents_required', message: 'Potvrďte souhlasy.', retry_after: null } satisfies SignInError;
const phone = { code: 'invalid_phone', message: 'Neplatné číslo.' } satisfies PhoneCodeError;
const validation = { message: 'Neplatný vstup.', errors: { phone: ['Povinné.'] } } satisfies PhoneCodeError;

// 409 i 429 mají tentýž typ odmítnutí jako 422; 429 navíc hlavičku Retry-After.
const conflictIsRejection: Same<DetailsConflict, Rejection> = true;
const limitedIsRejection: Same<NonceLimited['content']['application/json'], Rejection> = true;
const retryAfter: NonceLimited['headers']['Retry-After'] = 30;

function reason(error: SignInError | PhoneCodeError): string | null {
  return 'code' in error ? error.code : null;
}

describe('odmítnutí v generovaném klientovi', () => {
  it('rozliší kód odmítnutí od validačních chyb', () => {
    expect(reason(signIn)).toBe('consents_required');
    expect(reason(phone)).toBe('invalid_phone');
    expect(reason(validation)).toBeNull();
  });

  it('409 a 429 sdílí typ odmítnutí, 429 nese Retry-After', () => {
    expect([conflictIsRejection, limitedIsRejection]).toEqual([true, true]);
    expect(retryAfter).toBe(30);
  });
});
