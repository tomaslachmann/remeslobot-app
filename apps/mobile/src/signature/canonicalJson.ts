/**
 * Kanonický JSON podle RFC 8785 (JCS), stejný jako `CanonicalJson` serveru; vektory jsou
 * v `packages/contracts/signatures/jcs.json`. Řetězce a čísla zapisuje `JSON.stringify` přesně
 * podle JCS (ECMAScript je jeho základ), klíče objektů jdou podle jednotek UTF-16, což je výchozí
 * řazení `sort`. Hodnota `undefined` v objektu chybí, jako v `JSON.stringify`.
 */
export function canonicalJson(value: unknown): string {
  if (Array.isArray(value)) return `[${value.map(canonicalJson).join(',')}]`;
  if (typeof value === 'object' && value !== null) {
    const entries = Object.entries(value).filter(([, item]) => item !== undefined);
    // `sort` na vlastním poli: Hermes `toSorted` nemá.
    entries.sort(([a], [b]) => (a < b ? -1 : a > b ? 1 : 0));

    return `{${entries.map(([key, item]) => `${JSON.stringify(key)}:${canonicalJson(item)}`).join(',')}}`;
  }
  if (typeof value === 'number' && !Number.isFinite(value)) throw new RangeError('JCS nezná NaN ani nekonečno.');
  const text = JSON.stringify(value);
  if (text === undefined) throw new TypeError(`JCS nezná hodnotu typu ${typeof value}.`);

  return text;
}
