// Normalizace a rozdělení přepisu na tokeny. Bez Intl a bez `normalize`, aby to běželo i v Hermesu.

const BEZ_HACKU: Readonly<Record<string, string>> = {
  á: 'a', ä: 'a', č: 'c', ď: 'd', é: 'e', ě: 'e', í: 'i', ĺ: 'l', ľ: 'l', ň: 'n',
  ó: 'o', ô: 'o', ö: 'o', ŕ: 'r', ř: 'r', š: 's', ť: 't', ú: 'u', ů: 'u', ü: 'u',
  ý: 'y', ž: 'z',
};

/** Malá písmena bez diakritiky: „Horákové“ → „horakove“. */
export function holy(s: string): string {
  let v = '';
  for (const ch of s.toLowerCase()) v += BEZ_HACKU[ch] ?? ch;
  return v;
}

export type Token =
  | { readonly druh: 'slovo'; readonly klic: string; readonly text: string }
  /** Číslo zapsané číslicemi; `hodnota` v tisícinách, `cifer` je délka celé části. */
  | {
      readonly druh: 'cislo';
      readonly klic: string;
      readonly text: string;
      readonly hodnota: number;
      readonly cele: boolean;
      readonly cifer: number;
      readonly desetin: number;
      /**
       * „1.400“: hodnota v tisícinách, kdyby tečka oddělovala tisíce (tečka a přesně tři číslice).
       * Jestli oddělovač tisíců opravdu je, rozhodne až parser podle jednotky nebo měny za číslem.
       */
      readonly tisice: number | null;
    }
  /** „8:30“. */
  | { readonly druh: 'hodiny'; readonly klic: string; readonly text: string }
  /** Čárka, tečka, otazník; nebo pauza v řeči vložená stabilizátorem. */
  | { readonly druh: 'hranice'; readonly klic: string; readonly text: string; readonly pauza: boolean }
  /** Čárka mezi slovem a číslicí bez mezer („pět,20“). */
  | { readonly druh: 'desetinna'; readonly klic: string; readonly text: string }
  /** „×“, „*“, „/“, „,-“. */
  | { readonly druh: 'znak'; readonly klic: string; readonly text: string };

const PISMENA = 'a-záäčďéěíĺľňóôöŕřšťúůüýž';
const VZOR = new RegExp(
  [
    '(\\d{1,2}:\\d{2})', // 1 hodiny
    '(\\d+(?:[.,]\\d+)?)', // 2 číslo
    '(m²|m2(?![0-9]))', // 3 m²
    `([${PISMENA}]+)`, // 4 slovo
    '(,-)', // 5 ,-
    '([,.;!?…])', // 6 interpunkce
    '([×*/+])', // 7 znak
    '(\\s+)', // 8 mezera
    '([\\s\\S])', // 9 cokoli jiného
  ].join('|'),
  'gy',
);

/** Rozdělí přepis na tokeny. Stejný začátek textu dá vždy stejné tokeny. */
export function tokeny(vstup: string): Token[] {
  const maly = vstup.toLowerCase();
  const puvodni = maly.length === vstup.length ? vstup : maly;
  const vysledek: Token[] = [];
  VZOR.lastIndex = 0;
  let m: RegExpExecArray | null;
  while ((m = VZOR.exec(maly)) !== null) {
    const zacatek = m.index;
    const konec = VZOR.lastIndex;
    const text = puvodni.slice(zacatek, konec);
    if (m[1] !== undefined) {
      const [h = '0', min = '00'] = m[1].split(':');
      vysledek.push({ druh: 'hodiny', klic: `${h.padStart(2, '0')}:${min}`, text });
    } else if (m[2] !== undefined) {
      const [cela = '0', des = ''] = m[2].split(/[.,]/);
      const desetiny = des.slice(0, 3).padEnd(3, '0');
      vysledek.push({
        druh: 'cislo',
        klic: m[2],
        text,
        hodnota: Number(cela) * 1000 + Number(desetiny),
        cele: des === '',
        cifer: cela.length,
        desetin: des.length,
        tisice: m[2].includes('.') && des.length === 3 ? (Number(cela) * 1000 + Number(des)) * 1000 : null,
      });
    } else if (m[3] !== undefined) {
      vysledek.push({ druh: 'slovo', klic: 'm2', text });
    } else if (m[4] !== undefined) {
      vysledek.push({ druh: 'slovo', klic: holy(m[4]), text });
    } else if (m[5] !== undefined) {
      vysledek.push({ druh: 'znak', klic: ',-', text });
    } else if (m[6] !== undefined) {
      const predtim = maly[zacatek - 1];
      const potom = maly[konec];
      const lepena =
        m[6] === ',' &&
        predtim !== undefined &&
        potom !== undefined &&
        /\S/.test(predtim) &&
        /[0-9]/.test(potom);
      vysledek.push(
        lepena
          ? { druh: 'desetinna', klic: ',', text }
          : { druh: 'hranice', klic: m[6], text, pauza: false },
      );
    } else if (m[7] !== undefined) {
      vysledek.push({ druh: 'znak', klic: m[7] === '*' ? '×' : m[7], text });
    }
    // mezery a neznámé znaky se zahazují
  }
  return vysledek;
}

/** Klíč slova (malá písmena bez diakritiky), nebo null, když token slovem není. */
export function slovo(t: Token | undefined): string | null {
  return t !== undefined && t.druh === 'slovo' ? t.klic : null;
}

/** Hranice vložená za pauzu v řeči. */
export const PAUZA: Token = { druh: 'hranice', klic: '|', text: '', pauza: true };
