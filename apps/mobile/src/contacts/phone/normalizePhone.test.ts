import { describe, expect, it } from 'vitest';
import { normalizePhone } from './normalizePhone';

/*
 * Normalizace čísel jako na serveru (#238): příklady jsou opsané z `apps/api/tests/Unit/People/IdentifierTypesTest.php`.
 * Když se tam příklad změní, mění se i tady, jinak se otisky kontaktů nesejdou.
 */
describe('telefonní číslo z kontaktů', () => {
  it.each([
    ['+420777123456', '+420777123456'],
    ['+420 777 123 456', '+420777123456'],
    ['777 123 456', '+420777123456'],
    ['777-123-456', '+420777123456'],
    ['00420 777 123 456', '+420777123456'],
    ['(+420) 777 123 456', '+420777123456'],
    ['+421 905 123 456', '+421905123456'],
    ['+49 30 1234567', '+49301234567'],
    ['tel:+420777123456', '+420777123456'],
    ['777/123/456', '+420777123456'],
    ['+420\u00A0777\u00A0123\u00A0456', '+420777123456'],
    ['777\u202F123\u202F456', '+420777123456'],
  ])('%j převede na E.164 stejně jako server', (written, e164) => {
    expect(normalizePhone(written)).toBe(e164);
  });

  it.each(['', 'anonymous', '1234', '+420 123', '777 123 45', '+420 777 123 456 789', 'jan@novak.cz', 'zavolej 777123456', '777-CALL-ME', '777 123 456 ext. 12', '+420 777 123 456 #12', 'tel:'])(
    '%j odmítne stejně jako server',
    (written) => {
      expect(normalizePhone(written)).toBeNull();
    },
  );

  it.each(['600 123 456', '+420 740 123 456', '+420 300 123 456'])('%j má správnou délku, ale v plánu číslování není: odmítne (úplná metadata jako server)', (written) => {
    expect(normalizePhone(written)).toBeNull();
  });

  it('totéž číslo v libovolném zápisu dá jeden výsledek', () => {
    const written = ['603 118 427', '603118427', '+420603118427', '00420603118427', ' (603) 118-427 ', 'TEL:+420 603 118 427', '603.118.427'];

    expect(new Set(written.map((value) => normalizePhone(value)))).toEqual(new Set(['+420603118427']));
  });

  it('číslo bez předvolby bere podle regionu firmy', () => {
    expect(normalizePhone('0905 123 456', 'SK')).toBe('+421905123456');
    expect(normalizePhone('0905 123 456')).toBeNull();
    expect(normalizePhone('777 123 456', 'XX')).toBeNull();
  });
});
