import { describe, expect, it } from 'vitest';
import phone from '../../../../../packages/contracts/identifiers/phone.json';
import { normalizePhone, shownPhone } from './normalizePhone';

/* Normalizace čísel jako na serveru (#238): společné případy čte i `apps/api/tests/Unit/People/IdentifierTypesTest.php`. */
describe('telefonní číslo z kontaktů', () => {
  it.each(phone.cases)('$written v regionu $region je $e164, stejně jako na serveru', ({ written, region, e164 }) => {
    expect(normalizePhone(written, region)).toBe(e164);
  });

  it('k přečtení má číslo mezery, nečitelné zůstane, jak je', () => {
    expect(['+420602111222', '+421905123456', '+999'].map(shownPhone)).toEqual(['+420 602 111 222', '+421 905 123 456', '+999']);
  });

  it('region, který knihovna nezná, číslo bez předvolby nepřevede a nespadne', () => {
    expect(normalizePhone('777 123 456', 'XX')).toBeNull();
  });
});
