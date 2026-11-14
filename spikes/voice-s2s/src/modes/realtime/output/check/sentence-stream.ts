// Dělení streamu textu na věty pro soudce: knihovní segmentace `Intl.Segmenter` (ICU, čeština), žádný regex ani
// seznam zkratek nad jazykem (ADR 0041). Poslední úsek bufferu čeká na další deltu nebo konec odpovědi, protože
// teprve další text řekne, jestli věta skončila.
//
// Jediné strukturní pravidlo navíc: hranice hned za číslicí s tečkou se nebere („20. 11.“, „3. patro“); ICU ji
// před číslicí nebo velkým písmenem udělá. Je to tvar zápisu čísla, ne porozumění jazyku. Zkratku před velkým
// písmenem („Ing. Novák“) ICU rozdělí: soudce pak dostane dva kratší úseky s dosud schváleným textem, nic se neztratí.
const segmenter = new Intl.Segmenter('cs', { granularity: 'sentence' });

const DIGIT_0 = 48;
const DIGIT_9 = 57;

/** Končí úsek (bez mezer na konci) číslicí a tečkou? */
function endsWithNumberDot(segment: string): boolean {
  const text = segment.trimEnd();
  if (text.length < 2 || text[text.length - 1] !== '.') return false;
  const code = text.charCodeAt(text.length - 2);
  return code >= DIGIT_0 && code <= DIGIT_9;
}

/** Úseky textu podle ICU, se spojením úseku končícího číslem s tečkou s následujícím. */
function segments(text: string): string[] {
  const parts: string[] = [];
  let carry = '';
  for (const { segment } of segmenter.segment(text)) {
    // Úsek jen z bílých znaků (prázdný řádek mezi větami) patří k předchozí větě.
    if (carry === '' && segment.trim() === '' && parts.length > 0) {
      parts[parts.length - 1] += segment;
      continue;
    }
    carry += segment;
    if (endsWithNumberDot(carry)) continue;
    parts.push(carry);
    carry = '';
  }
  if (carry !== '') parts.push(carry);
  return parts;
}

export type SentenceStream = {
  /** Delta textu; vrátí věty, které už jsou celé. */
  push(text: string): string[];
  /** Konec odpovědi: zbytek bufferu (může být prázdný). */
  flush(): string;
  /** Kolik znaků čeká na konec věty (strop bufferu hlídá volající). */
  readonly pending: number;
};

export function sentenceStream(): SentenceStream {
  let buffer = '';
  return {
    push(text) {
      buffer += text;
      const parts = segments(buffer);
      buffer = parts.pop() ?? '';
      return parts;
    },
    flush() {
      const rest = buffer;
      buffer = '';
      return rest;
    },
    get pending() {
      return buffer.length;
    },
  };
}
