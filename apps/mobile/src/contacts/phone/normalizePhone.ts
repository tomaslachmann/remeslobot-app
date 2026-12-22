import { parsePhoneNumberFromString } from 'libphonenumber-js/max';

/** Region čísel bez předvolby. Server bere region firmy (`Company::DEFAULT_PHONE_REGION`), ten ale kontrakt telefonu neposílá. */
export const DEFAULT_PHONE_REGION = 'CZ';

/** Vodorovné mezery jako `\h` v PCRE na serveru (i nezlomitelné z kopírování z webu). */
const HORIZONTAL_SPACES = /[\t \u00A0\u1680\u180E\u2000-\u200A\u202F\u205F\u3000]+/g;
/** Okraje, které ořízne `trim()` v PHP. */
const PHP_TRIM = /^[ \t\n\r\0\v]+|[ \t\n\r\0\v]+$/g;
/** Tvar čísla jako `PhoneType::SHAPE` na serveru: volitelně `tel:`, pak jen `+`, číslice, mezery a oddělovače `().-/`. */
const SHAPE = /^(?:tel:)?([0-9 \t\n\v\f\r().\-/+]+)$/i;

/**
 * Telefonní číslo v E.164 (`+420777123456`) stejně jako `PhoneType::normalize` na serveru (#238): stejný tvar,
 * číslo bez předvolby je z regionu `region`, číslo mimo plán číslování je neplatné. Otisk kontaktu vzniká z výsledku,
 * proto musí telefon i server dojít ke stejnému řetězci. Neplatné číslo je `null`. Strukturovaný identifikátor,
 * ne porozumění jazyku (ADR 0041).
 */
export function normalizePhone(value: string, region: string = DEFAULT_PHONE_REGION): string | null {
  const shape = SHAPE.exec(value.replace(HORIZONTAL_SPACES, ' ').replace(PHP_TRIM, ''));
  if (shape === null || shape[1] === undefined) return null;
  // Neznámý region knihovna vyhodí; číslo se pak nedá normalizovat stejně jako na serveru.
  try {
    const number = parsePhoneNumberFromString(shape[1], { defaultCountry: region as 'CZ' });

    return number?.isValid() === true ? number.number : null;
  } catch {
    return null;
  }
}
