// Tokeny → fráze: čísla s jednotkami, lidé, položky ceníku, volný text, klíčová slova vět a oprav.

import type { Clovek, DruhTerminu, PolozkaCeniku, Veta } from './typy.js';
import type { Token } from './text.js';
import { kvantita, zacinaCislo, type Kvantita } from './cisla.js';
import { cas, den, jeTerminova } from './kdy.js';
import {
  jeJmeno,
  jeSlovoPolozky,
  najdiCloveka,
  najdiPolozku,
  type pripravCenik,
  type pripravLidi,
} from './shoda.js';

export type Fraze = (
  | { readonly druh: 'hranice'; readonly pauza: boolean }
  | { readonly druh: 'oprava' }
  | { readonly druh: 'kvantita'; readonly k: Kvantita }
  | { readonly druh: 'clovek'; readonly moznosti: readonly Clovek[] }
  | { readonly druh: 'polozka'; readonly moznosti: readonly PolozkaCeniku[] }
  | { readonly druh: 'volny' }
  | { readonly druh: 'veta'; readonly veta: Veta }
  | { readonly druh: 'druhTerminu'; readonly hodnota: DruhTerminu }
  | { readonly druh: 'den'; readonly hodnota: string }
  | { readonly druh: 'cas'; readonly hodnota: string }
) & {
  /** Řečený text fráze. */
  readonly text: string;
  /** Index tokenu, kde fráze začíná a kde končí (exkluzivně). */
  readonly od: number;
  readonly do: number;
};

const OPRAVY = new Set(['teda', 'tedy', 'ne', 'oprava', 'opravuju', 'vlastne', 'pardon', 'promin', 'sorry', 'respektive', 'spis']);

const VETY: Readonly<Record<string, Veta>> = {
  faktura: 'faktura', fakturu: 'faktura', fakturuj: 'faktura', vyfakturuj: 'faktura', fakturovat: 'faktura',
  vyfakturovat: 'faktura', fakturace: 'faktura', fakturku: 'faktura', fakturujem: 'faktura', fakturujeme: 'faktura',
  termin: 'termin', terminu: 'termin', naplanuj: 'termin', naplanovat: 'termin', prijedu: 'termin', prijdu: 'termin',
  polozka: 'polozka', polozku: 'polozka', polozky: 'polozka', pridej: 'polozka', pripis: 'polozka',
  pripsat: 'polozka', nabidka: 'polozka', nabidku: 'polozka', nabidky: 'polozka', nabidce: 'polozka',
};

const ZAMERENI = new Set(['zamereni', 'zamerit', 'zmerit', 'zamerovat', 'zamerovani']);
const PRACE = new Set(['prace', 'praci']);

/** Slova bez obsahu. Oddělují úseky volného textu. */
const VYPLN = new Set([
  'a', 'i', 'pak', 'jeste', 'taky', 'tak', 'plus', 'pan', 'pani', 'panu', 'pana', 'panem', 'u', 'pro', 'to',
  'je', 'jsem', 'jsme', 'bylo', 'byla', 'byl', 'mam', 'mame', 'tam', 'tu', 'ten', 'ta', 'ty', 'toho', 'tomu',
  'no', 'jo', 'ee', 'eee', 'ehm', 'hm', 'hmm', 'mm', 'dobre', 'takze', 'prosim', 'jako', 'do', 'od', 's', 'se',
  'z', 'ze', 'v', 've', 'k', 'ke', 'o', 'mi', 'me', 'jim', 'ji', 'jeho', 'jeji', 'jejich', 'mu', 'dej', 'dat',
  'napis', 'zapis', 'posli', 'poslat', 'udelej', 'hotovo', 'konec', 'vsechno', 'na', 'za', 'po', 'celkem',
  'nebo', 'pristi', 'tyden', 'tydnu', 'ok', 'okej', 'super', 'diky', 'hele', 'cau', 'zakaznik', 'zakaznice',
  'zakaznikovi', 'zakaznici', 'tomhle', 'tohle', 'tady', 'jen', 'jenom', 'uz', 'ji', 'ho', 'jim', 'nam',
  'rano', 'odpoledne', 'vecer', 'dopoledne', 'hodin', 'metru', 'kusu',
]);

/** Před číslem dělá z čísla cenu. */
const CENOVE = new Set(['po', 'za']);

export interface Zdroje {
  readonly lide: ReturnType<typeof pripravLidi>;
  readonly cenik: ReturnType<typeof pripravCenik>;
  readonly dnes: string;
}

function textUseku(tokeny: readonly Token[], od: number, do_: number): string {
  return tokeny
    .slice(od, do_)
    .filter((t) => t.druh !== 'hranice')
    .map((t) => t.text)
    .join(' ')
    .replace(/ ?, ?/g, ',');
}

/**
 * Rozdělí tokeny na fráze. `terminova` říká, že věta je o termínu, i když to tyto tokeny
 * samy neříkají (vyřčeno dřív).
 */
export function fraze(tokeny: readonly Token[], zdroje: Zdroje, terminova: boolean): Fraze[] {
  const vysledek: Fraze[] = [];
  const termin = terminova || jeTerminova(tokeny);
  let usek: number[] = [];

  const uzavriUsek = (): void => {
    if (usek.length > 0) vysledek.push(...rozlozUsek(tokeny, usek, zdroje));
    usek = [];
  };
  const pridej = (f: Fraze): void => {
    uzavriUsek();
    vysledek.push(f);
  };

  let i = 0;
  while (i < tokeny.length) {
    const t = tokeny[i];
    if (t === undefined) break;
    if (t.druh === 'hranice') {
      pridej({ druh: 'hranice', pauza: t.pauza, text: t.text, od: i, do: i + 1 });
      i++;
      continue;
    }
    const k = t.druh === 'slovo' ? t.klic : '';
    if (OPRAVY.has(k)) {
      pridej({ druh: 'oprava', text: t.text, od: i, do: i + 1 });
      i++;
      continue;
    }
    if (termin) {
      const d = den(tokeny, i, zdroje.dnes);
      if (d !== null) {
        pridej({ druh: 'den', hodnota: d.hodnota, text: textUseku(tokeny, i, d.konec), od: i, do: d.konec });
        i = d.konec;
        continue;
      }
      const c = cas(tokeny, i);
      if (c !== null) {
        pridej({ druh: 'cas', hodnota: c.hodnota, text: textUseku(tokeny, i, c.konec), od: i, do: c.konec });
        i = c.konec;
        continue;
      }
      if (PRACE.has(k)) {
        pridej({ druh: 'druhTerminu', hodnota: 'prace', text: t.text, od: i, do: i + 1 });
        i++;
        continue;
      }
    }
    if (ZAMERENI.has(k)) {
      pridej({ druh: 'druhTerminu', hodnota: 'zamereni', text: t.text, od: i, do: i + 1 });
      i++;
      continue;
    }
    // „po šesti stech“, „za osm tisíc“
    if (CENOVE.has(k) && zacinaCislo(tokeny, i + 1)) {
      const q = kvantita(tokeny, i + 1);
      if (q !== null) {
        const penize = q.penize === 'kc' || q.penize === null ? (k === 'po' ? 'po' : 'za') : q.penize;
        const kk: Kvantita = q.jednotka === null ? { ...q, penize: q.zaJednotku !== null ? 'po' : penize } : q;
        pridej({ druh: 'kvantita', k: kk, text: textUseku(tokeny, i, q.konec), od: i, do: q.konec });
        i = q.konec;
        continue;
      }
    }
    const q = kvantita(tokeny, i);
    if (q !== null) {
      pridej({ druh: 'kvantita', k: q, text: textUseku(tokeny, i, q.konec), od: i, do: q.konec });
      i = q.konec;
      continue;
    }
    const veta = VETY[k];
    if (veta !== undefined) {
      pridej({ druh: 'veta', veta, text: t.text, od: i, do: i + 1 });
      i++;
      continue;
    }
    if (t.druh === 'slovo' && !VYPLN.has(k)) {
      usek.push(i);
      i++;
      continue;
    }
    // výplň, osamělé znaky
    uzavriUsek();
    i++;
  }
  uzavriUsek();
  return vysledek;
}

/** Úsek obsahových slov → lidé, položky ceníku, volný text. */
function rozlozUsek(tokeny: readonly Token[], indexy: readonly number[], zdroje: Zdroje): Fraze[] {
  const vysledek: Fraze[] = [];
  const klice = indexy.map((i) => {
    const t = tokeny[i];
    return t !== undefined && t.druh === 'slovo' ? t.klic : '';
  });
  let volnyOd = -1;
  const zavriVolny = (az: number): void => {
    if (volnyOd < 0) return;
    const od = indexy[volnyOd] ?? 0;
    const doT = (indexy[az - 1] ?? od) + 1;
    vysledek.push(...polozkyNeboVolny(tokeny, indexy.slice(volnyOd, az), klice.slice(volnyOd, az), zdroje, od, doT));
    volnyOd = -1;
  };
  let p = 0;
  while (p < klice.length) {
    const k = klice[p] ?? '';
    // slovo, které víc sedí na položku než na jméno, jménem není
    const jmeno = jeJmeno(k, zdroje.lide);
    const clovek = jmeno >= 0.75 && !(jmeno < 1 && jeSlovoPolozky(k, zdroje.cenik)) ? najdiCloveka(klice.slice(p), zdroje.lide) : null;
    if (clovek !== null && clovek.moznosti.length > 0) {
      zavriVolny(p);
      const od = indexy[p] ?? 0;
      const doT = (indexy[p + clovek.slov - 1] ?? od) + 1;
      vysledek.push({ druh: 'clovek', moznosti: clovek.moznosti, text: textUseku(tokeny, od, doT), od, do: doT });
      p += clovek.slov;
      continue;
    }
    if (volnyOd < 0) volnyOd = p;
    p++;
  }
  zavriVolny(klice.length);
  return vysledek;
}

/** Souvislá slova bez lidí: rozdělí je na položky ceníku a volný text. */
function polozkyNeboVolny(
  tokeny: readonly Token[],
  indexy: readonly number[],
  klice: readonly string[],
  zdroje: Zdroje,
  od: number,
  doT: number,
): Fraze[] {
  // slova, která do ceníku nepatří, tvoří volný text; souvislé ceníkové úseky se hledají jako celek
  const vysledek: Fraze[] = [];
  let a = 0;
  while (a < klice.length) {
    const vCeniku = jeSlovoPolozky(klice[a] ?? '', zdroje.cenik);
    let b = a + 1;
    while (b < klice.length && jeSlovoPolozky(klice[b] ?? '', zdroje.cenik) === vCeniku) b++;
    const tOd = indexy[a] ?? od;
    const tDo = (indexy[b - 1] ?? doT - 1) + 1;
    const text = textUseku(tokeny, tOd, tDo);
    if (vCeniku) {
      vysledek.push(...rozdelPolozky(tokeny, indexy.slice(a, b), klice.slice(a, b), zdroje));
    } else {
      vysledek.push({ druh: 'volny', text, od: tOd, do: tDo });
    }
    a = b;
  }
  return vysledek;
}

/** „vinyl lišty“ → dvě položky; „pokládka vinylu“ → jedna. */
function rozdelPolozky(tokeny: readonly Token[], indexy: readonly number[], klice: readonly string[], zdroje: Zdroje): Fraze[] {
  const vysledek: Fraze[] = [];
  let a = 0;
  while (a < klice.length) {
    // nejdelší úsek od `a`, jehož všechna slova patří jedné položce
    let b = klice.length;
    while (b > a + 1 && !zdroje.cenik.some((p) => klice.slice(a, b).every((k) => jeSlovoPolozky(k, [p])))) b--;
    const shoda = najdiPolozku(klice.slice(a, b), zdroje.cenik);
    const tOd = indexy[a] ?? 0;
    const tDo = (indexy[b - 1] ?? tOd) + 1;
    if (shoda !== null) {
      vysledek.push({ druh: 'polozka', moznosti: shoda.moznosti, text: textUseku(tokeny, tOd, tDo), od: tOd, do: tDo });
    }
    a = b;
  }
  return vysledek;
}
