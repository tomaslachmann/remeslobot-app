import { describe, expect, it } from 'vitest';
import phone from '../../../../../packages/contracts/identifiers/phone.json';
import { normalizePhone } from './normalizePhone';

/* Normalizace čísel jako na serveru (#238): společné případy čte i `apps/api/tests/Unit/People/IdentifierTypesTest.php`. */
describe('telefonní číslo z kontaktů', () => {
  it.each(phone.cases)('$written v regionu $region je $e164, stejně jako na serveru', ({ written, region, e164 }) => {
    expect(normalizePhone(written, region)).toBe(e164);
  });

  it('region, který knihovna nezná, číslo bez předvolby nepřevede a nespadne', () => {
    expect(normalizePhone('777 123 456', 'XX')).toBeNull();
  });
});
