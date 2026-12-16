import { decimalComma } from './decimalComma';

/** Nezlomitelná mezera: číslo se od měny ani uprostřed tisíců nezalomí. */
const NBSP = ' ';

/** Znaménko minus (U+2212), ne spojovník: nezalomí se od čísla a čtečka ho přečte jako minus. */
const MINUS = '\u2212';

/** Značka měny (ISO 4217); neznámá měna zůstane kódem, aby se částka nevydávala za koruny. */
const symbols: Readonly<Record<string, string>> = { CZK: 'Kč' };

/**
 * Částka v haléřích z API, jak ji čte člověk: „8 470 Kč“, „8 470,50 Kč“, „−0,40 Kč“ (znaménko minus U+2212). Haléře jen když jsou;
 * nic se nepočítá ani nezaokrouhluje, jen zapíše (stejně jako `SpokenAmount` na serveru).
 */
export function amountOf(hellers: number, currency = 'CZK'): string {
  const whole = Math.trunc(Math.abs(hellers) / 100);
  const rest = Math.abs(hellers) % 100;
  const grouped = String(whole).replace(/\B(?=(\d{3})+(?!\d))/g, NBSP);
  const symbol = Object.hasOwn(symbols, currency) ? symbols[currency] : currency;

  return `${hellers < 0 ? MINUS : ''}${grouped}${rest === 0 ? '' : `,${String(rest).padStart(2, '0')}`}${NBSP}${symbol}`;
}

/**
 * Desetinné číslo z API jako text („24.500“ ze sloupce `numeric`): „24,5“. Nuly na konci odpadnou, nic se
 * nezaokrouhluje. Co není číslo v tomhle tvaru, je `undefined`.
 */
export function decimalOf(value: string): string | undefined {
  if (!/^-?\d+(\.\d+)?$/.test(value)) return undefined;
  const [whole = '', fraction = ''] = value.split('.');
  const kept = fraction.replace(/0+$/, '');

  return kept === '' ? whole : `${whole},${kept}`;
}

/** Sazba nebo sleva z bazických bodů (setin procenta): 2100 je „21 %“, 1250 „12,5 %“. */
export const percentOf = (basisPoints: number): string => `${decimalComma(basisPoints / 100)}${NBSP}%`;

/** IBAN po čtyřech znacích oddělených mezerou, ať se na mobilu láme na mezeře, ne uprostřed čísla. Jen zobrazení. */
export const ibanOf = (iban: string): string => (iban.replaceAll(/\s+/g, '').match(/.{1,4}/g) ?? []).join(' ');

/** Částka v haléřích jako text do pole („1250“, „1250,5“, „350,05“): bez měny a mezer, čárka jako u čtení. Nic se nezaokrouhluje. */
export function plainAmountOf(hellers: number): string {
  const whole = Math.trunc(hellers / 100);
  const rest = hellers % 100;

  return rest === 0 ? String(whole) : `${whole},${String(rest).padStart(2, '0').replace(/0$/, '')}`;
}

/** Čárka nebo tečka jako desetinný oddělovač; mezery a nezlomitelné mezery (tisíce) odpadnou. */
const typedNumber = (text: string): string => text.replaceAll(/[\s\u00A0]/g, '').replace(',', '.');

/**
 * Cena, jak ji řemeslník napsal („350“, „1 250,5“), v haléřích. Nejvýš dvě desetinná místa; co číslo v tomhle tvaru
 * není, je `undefined`. Jen převod zápisu (celé a haléře ze znaků), nic se nepočítá.
 */
export function hellersOf(text: string): number | undefined {
  const match = /^(\d+)(?:\.(\d{1,2}))?$/.exec(typedNumber(text));
  if (match === null) return undefined;
  const hellers = Number(match[1]) * 100 + Number((match[2] ?? '').padEnd(2, '0'));

  return Number.isSafeInteger(hellers) ? hellers : undefined;
}

/**
 * Množství, jak ho řemeslník napsal („24“, „12,5“), jako text s tečkou pro API (nejvýš tři desetinná místa). Nulu
 * a nečíslo odmítne. Zápis „1.500“ (nenulové celé, tečka, přesně tři číslice) je nejednoznačný: může být jeden a půl,
 * i tisíc pět set; odmítne se, ať řemeslník napíše čárku („1,5“, „1500“).
 */
export function quantityFrom(text: string): string | undefined {
  const typed = typedNumber(text);
  if (!/^\d+(\.\d{1,3})?$/.test(typed) || Number(typed) === 0) return undefined;
  const ambiguous = /^[1-9]\d*\.\d{3}$/.test(typed) && !text.includes(',');

  return ambiguous ? undefined : typed;
}
