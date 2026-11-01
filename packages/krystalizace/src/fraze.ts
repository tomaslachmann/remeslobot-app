// Tokeny → fráze: čísla s jednotkami, lidé, položky ceníku, volný text, klíčová slova vět a oprav.

import type { Clovek, DruhTerminu, PolozkaCeniku, Veta } from './typy.js';
import { slovo, type Token } from './text.js';
import { kvantita, zacinaCislo, type Kvantita } from './cisla.js';
import { cas, den, jeSlovoDne } from './kdy.js';
import { jeJmeno, jeSlovoPolozky, najdiCloveka, najdiPolozku, spolecnePolozky, type Hledani } from './shoda.js';

export type Fraze = (
  | { readonly druh: 'hranice'; readonly pauza: boolean }
  | { readonly druh: 'oprava' }
  /** `kPolozce`: „pět set za dopravu“, cena patří následující položce, ne předchozímu řádku. */
  | { readonly druh: 'kvantita'; readonly k: Kvantita; readonly kPolozce: boolean }
  | { readonly druh: 'clovek'; readonly moznosti: readonly Clovek[] }
  | { readonly druh: 'polozka'; readonly moznosti: readonly PolozkaCeniku[] }
  | { readonly druh: 'volny' }
  /** Úsek, kterému stabilizátor nerozumí a který patří do `zbytek` („za hodinu“). */
  | { readonly druh: 'zbytek' }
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

/**
 * Slova opravy. „vlastně“ a „spíš“ samy opravou nejsou („a vlastně lišty…“ přidává řádek);
 * opravou jsou jen spolu s „teda“ nebo „ne“, a to dělá oprava z „teda“ a „ne“, ne z nich.
 */
const OPRAVY = new Set(['teda', 'tedy', 'ne', 'oprava', 'opravuju', 'pardon', 'promin', 'sorry', 'respektive']);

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
  // váhání a změkčovadla kolem opravy: „ne počkej, dvacet dva“, „teda vlastně ve čtvrtek“
  'pockej', 'pockejte', 'moment', 'vlastne', 'spis',
]);

/** Před číslem dělá z čísla cenu. */
const CENOVE = new Set(['po', 'za']);

export interface Zdroje {
  readonly hledani: Hledani;
  readonly dnes: string;
}

/** Říkají tokeny výslovně fakturu nebo položku? Pak to není termín, i když padne „dneska“. */
export function jeVetaBezTerminu(tokeny: readonly Token[]): boolean {
  return tokeny.some((t) => {
    const v = t.druh === 'slovo' ? VETY[t.klic] : undefined;
    return v === 'faktura' || v === 'polozka';
  });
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
 * Rozdělí tokeny na fráze. `termin` říká, že věta je o termínu (rozhodne volající nad celou
 * nahrávkou); jen pak jsou „v osm“ čas, „zítra“ den a „práce“ druh termínu.
 */
export function fraze(tokeny: readonly Token[], zdroje: Zdroje, termin: boolean): Fraze[] {
  const vysledek: Fraze[] = [];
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
    if (!termin && jeSlovoDne(k)) {
      // „dneska tři hodiny práce, fakturuj“: den mimo termín nic neznamená
      uzavriUsek();
      i++;
      continue;
    }
    if (ZAMERENI.has(k)) {
      pridej({ druh: 'druhTerminu', hodnota: 'zamereni', text: t.text, od: i, do: i + 1 });
      i++;
      continue;
    }
    // „po šesti stech“, „za osm tisíc“
    if (CENOVE.has(k) && zacinaCislo(tokeny, i + 1)) {
      const q = kvantita(tokeny, i + 1, true);
      if (q !== null && k === 'za' && q.jednotka === 'h' && q.penize === null && q.zaJednotku === null) {
        // „práce za hodinu šest set“: cena za hodinu, počet hodin chybí
        const c = q.tisiciny === 1000 ? kvantita(tokeny, q.konec) : null;
        if (c !== null && jeHolaCastka(c)) {
          const kk: Kvantita = { ...c, penize: 'po', zaJednotku: 'h' };
          pridej({ druh: 'kvantita', k: kk, kPolozce: false, text: textUseku(tokeny, i, c.konec), od: i, do: c.konec });
          i = c.konec;
          continue;
        }
        // „za hodinu jsem tam“: kdy, ne kolik ani za kolik
        pridej({ druh: 'zbytek', text: textUseku(tokeny, i, q.konec), od: i, do: q.konec });
        i = q.konec;
        continue;
      }
      if (q !== null) {
        const penize = q.penize === 'kc' || q.penize === null ? (k === 'po' ? 'po' : 'za') : q.penize;
        const kk: Kvantita = q.jednotka === null ? { ...q, penize: q.zaJednotku !== null ? 'po' : penize } : q;
        pridej({ druh: 'kvantita', k: kk, kPolozce: false, text: textUseku(tokeny, i, q.konec), od: i, do: q.konec });
        i = q.konec;
        continue;
      }
    }
    const q = kvantita(tokeny, i);
    if (q !== null) {
      pridej({ druh: 'kvantita', k: q, kPolozce: false, text: textUseku(tokeny, i, q.konec), od: i, do: q.konec });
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
  return sCenouKPolozce(vysledek, tokeny);
}

/** Částka bez jednotky a bez „po“, „za“ („šest set“, „600 Kč“). */
function jeHolaCastka(k: Kvantita): boolean {
  return k.jednotka === null && k.cinitele === null && k.zaJednotku === null && (k.penize === 'kc' || (k.penize === null && k.penezniTvar));
}

/**
 * „pět set za dopravu“, „tisíc dvě stě za odvoz“: částka, za kterou následuje „za“ a položka
 * nebo volný text, je cena té položky za celý řádek. Platí i uprostřed věty, kde by se jinak
 * přilepila k předchozímu řádku („vinyl dvacet metrů pět set za dopravu“).
 */
function sCenouKPolozce(f: Fraze[], tokeny: readonly Token[]): Fraze[] {
  return f.map((x, idx) => {
    if (x.druh !== 'kvantita') return x;
    const k = x.k;
    if (k.jednotka !== null || k.cinitele !== null || k.zaJednotku !== null || (k.penize !== null && k.penize !== 'kc')) return x;
    if (slovo(tokeny[x.do]) !== 'za') return x;
    const dalsi = f[idx + 1];
    if (dalsi === undefined || (dalsi.druh !== 'polozka' && dalsi.druh !== 'volny')) return x;
    // mezi „za“ a položkou smí být jen výplň („za tu dopravu“)
    for (let i = x.do + 1; i < dalsi.od; i++) {
      const w = slovo(tokeny[i]);
      if (w === null || !VYPLN.has(w)) return x;
    }
    return { ...x, k: { ...k, penize: 'za' }, kPolozce: true };
  });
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
    const jmeno = jeJmeno(k, zdroje.hledani);
    const clovek = jmeno >= 0.75 && !(jmeno < 1 && jeSlovoPolozky(k, zdroje.hledani)) ? najdiCloveka(klice.slice(p, p + 2), zdroje.hledani) : null;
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
    const vCeniku = jeSlovoPolozky(klice[a] ?? '', zdroje.hledani);
    let b = a + 1;
    while (b < klice.length && jeSlovoPolozky(klice[b] ?? '', zdroje.hledani) === vCeniku) b++;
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
    while (b > a + 1 && spolecnePolozky(klice.slice(a, b), zdroje.hledani).size === 0) b--;
    const shoda = najdiPolozku(klice.slice(a, b), zdroje.hledani);
    const tOd = indexy[a] ?? 0;
    const tDo = (indexy[b - 1] ?? tOd) + 1;
    if (shoda !== null) {
      vysledek.push({ druh: 'polozka', moznosti: shoda.moznosti, text: textUseku(tokeny, tOd, tDo), od: tOd, do: tDo });
    }
    a = b;
  }
  return vysledek;
}
