import { ParseError, parsePhoneNumberWithError, type PhoneNumber } from 'libphonenumber-js/max';

/** Vodorovné mezery jako `\h` v PCRE na serveru (i nezlomitelné z kopírování z webu). */
const HORIZONTAL_SPACES = /[\t \u00A0\u1680\u180E\u2000-\u200A\u202F\u205F\u3000]+/g;
/** Okraje, které ořízne `trim()` v PHP. */
const PHP_TRIM = /^[ \t\n\r\0\v]+|[ \t\n\r\0\v]+$/g;
/** Tvar čísla jako `PhoneType::SHAPE` na serveru: volitelně `tel:`, pak jen `+`, číslice, mezery a oddělovače `().-/`. */
const SHAPE = /^(?:tel:)?([0-9 \t\n\v\f\r().\-/+]+)$/i;
/** Víc `+` na začátku bere server jako jedno; mobilní knihovna takové číslo odmítne. */
const LEADING_PLUSES = /^[^0-9+]*\++/;

/** Přečte číslo; `null`, když ho knihovna nepřečte. Neznámou předvolbu za `+` řekne zvlášť, server ji zkouší ještě jinak. */
function parsed(text: string, region: string): PhoneNumber | 'unknown_country' | null {
  try {
    return parsePhoneNumberWithError(text, { defaultCountry: region as 'CZ' });
  } catch (error) {
    if (!(error instanceof ParseError)) throw error;

    return error.message === 'INVALID_COUNTRY' ? 'unknown_country' : null;
  }
}

/** `+00420…`: za `+` není předvolba, ale mezinárodní zápis `00`. Server pak zkusí číslo bez `+`; předvolba v něm ale být musí. */
function withoutPlus(text: string, region: string): PhoneNumber | null {
  const rest = text.slice(1);
  const number = parsed(rest, region);
  if (number === null || number === 'unknown_country') return null;

  return rest.replace(/[^0-9]/g, '').endsWith(number.number.slice(1)) ? number : null;
}

/**
 * Telefonní číslo v E.164 (`+420777123456`) stejně jako `PhoneType::normalize` na serveru (#238): stejný tvar,
 * číslo bez předvolby je z telefonního regionu firmy `region`, číslo mimo plán číslování je neplatné. Otisk kontaktu vzniká
 * z výsledku, proto musí telefon i server dojít ke stejnému řetězci; společné případy jsou v
 * `packages/contracts/identifiers/phone.json`. Neplatné číslo je `null`. Strukturovaný identifikátor, ne porozumění jazyku (ADR 0041).
 */
export function normalizePhone(value: string, region: string): string | null {
  const shape = SHAPE.exec(value.replace(HORIZONTAL_SPACES, ' ').replace(PHP_TRIM, ''));
  if (shape === null || shape[1] === undefined) return null;
  const text = shape[1].replace(LEADING_PLUSES, '+');
  const found = parsed(text, region);
  const number = found === 'unknown_country' ? (text.startsWith('+') ? withoutPlus(text, region) : null) : found;

  return number?.isValid() === true ? number.number : null;
}

/** Číslo v E.164 k přečtení: mezinárodní zápis s mezerami (`+420 777 123 456`) jako `PhoneType::shown` na serveru; co knihovna nepřečte, zůstane, jak je. */
export function shownPhone(e164: string): string {
  const number = parsed(e164, 'CZ');

  return number === null || number === 'unknown_country' ? e164 : number.formatInternational();
}

/** Je číslo tak, jak je zapsané v kontaktech, číslo `e164`? Bez předvolby se bere ze země čísla `e164`. */
export function sameNumber(written: string, e164: string): boolean {
  // Rychlé síto: převod tisíců čísel by zasekl obrazovku, poslední číslice má každý zápis stejné.
  if (!written.replace(/[^0-9]/g, '').endsWith(e164.slice(-4))) return false;
  const number = parsed(e164, 'CZ');

  return number !== null && number !== 'unknown_country' && normalizePhone(written, number.country ?? 'CZ') === e164;
}
