// Pomocníci testů. Všechno jde přes rozhraní modulu: `zacni` a `stabilize`.

import { stabilize, zacni, type Blok, type Kontext, type Slot, type SlotId, type Stav, type Vstup } from '../src/index.js';

export const KONTEXT: Kontext = {
  dnes: '2026-11-02', // pondělí
  lide: [
    { id: 'horakova', jmeno: 'Jana Horáková' },
    { id: 'horak', jmeno: 'Pavel Horák' },
    { id: 'svoboda', jmeno: 'Petr Svoboda' },
    { id: 'dvorakova', jmeno: 'Eva Dvořáková' },
    { id: 'novak', jmeno: 'Tomáš Novák' },
    { id: 'cerny', jmeno: 'Jiří Černý' },
  ],
  cenik: [
    { id: 'prace', nazev: 'práce', jednotka: 'h', cenaHalere: 65_000 },
    { id: 'vinyl', nazev: 'pokládka vinylu', jednotka: 'm2', cenaHalere: 35_000 },
    { id: 'laminat', nazev: 'pokládka laminátu', jednotka: 'm2', cenaHalere: 28_000 },
    { id: 'sokl', nazev: 'soklové lišty', jednotka: 'bm', cenaHalere: 12_000 },
    { id: 'prechod', nazev: 'přechodová lišta', jednotka: 'ks', cenaHalere: 25_000, aliasy: ['kolínko'] },
    { id: 'penetrace', nazev: 'penetrace', jednotka: 'm2', cenaHalere: 4_000 },
    { id: 'sterka', nazev: 'vyrovnávací stěrka', jednotka: 'm2', cenaHalere: 18_000 },
    { id: 'demontaz', nazev: 'demontáž koberce', jednotka: 'm2', cenaHalere: 6_000 },
    { id: 'doprava', nazev: 'doprava', jednotka: 'ks', cenaHalere: 50_000 },
  ],
};

/** Dvě Horákové: „Horáková“ je nejasná. */
export const DVE_HORAKOVE: Kontext = {
  ...KONTEXT,
  lide: [...KONTEXT.lide, { id: 'horakova-marie', jmeno: 'Marie Horáková' }],
};

/** Přehraje události a vrátí všechny stavy (první je počáteční). */
export function prehraj(udalosti: readonly Vstup[], kontext: Kontext = KONTEXT): Stav[] {
  const stavy: Stav[] = [zacni(kontext)];
  for (const u of udalosti) {
    const posledni = stavy[stavy.length - 1];
    if (posledni === undefined) throw new Error('chybí stav');
    stavy.push(stabilize(posledni, u));
  }
  return stavy;
}

/**
 * Rozpoznávač, který vrací přepis slovo po slově. Mezi slovy je `mezera` ms,
 * znak `|` v textu znamená pauzu v řeči (1 s ticha).
 */
export function mluv(text: string, od = 0, mezera = 120): { udalosti: Vstup[]; cas: number } {
  const udalosti: Vstup[] = [];
  let cas = od;
  let dosud = '';
  for (const usek of text.split('|')) {
    for (const slovo of usek.trim().split(/\s+/).filter(Boolean)) {
      dosud = dosud === '' ? slovo : `${dosud} ${slovo}`;
      cas += mezera;
      udalosti.push({ druh: 'prepis', text: dosud, cas });
    }
    if (text.includes('|')) {
      cas += 1000;
      udalosti.push({ druh: 'ticho', cas });
    }
  }
  return { udalosti, cas };
}

/** Celá věta až po domluvení; vrátí poslední stav. */
export function diktuj(text: string, kontext: Kontext = KONTEXT): Stav {
  const { udalosti, cas } = mluv(text);
  const stavy = prehraj([...udalosti, { druh: 'domluveno', cas: cas + 100 }], kontext);
  const posledni = stavy[stavy.length - 1];
  if (posledni === undefined) throw new Error('chybí stav');
  return posledni;
}

/** Všechny sloty bloku podle adresy. */
export function sloty(blok: Blok): Map<SlotId, Slot<unknown>> {
  const m = new Map<SlotId, Slot<unknown>>();
  const pridej = (id: SlotId, s: Slot<unknown> | null): void => {
    if (s !== null) m.set(id, s);
  };
  pridej('veta', blok.veta);
  pridej('kdo', blok.kdo);
  pridej('druh', blok.druh);
  pridej('den', blok.den);
  pridej('cas', blok.cas);
  blok.radky.forEach((r, i) => {
    pridej(`radky.${i}.co`, r.co);
    pridej(`radky.${i}.kolik`, r.kolik);
    pridej(`radky.${i}.cena`, r.cena);
  });
  return m;
}

/** Hodnota slotu bez textu a příznaku opravy, pro porovnání. */
export function jadro(s: Slot<unknown> | undefined): unknown {
  if (s === undefined) return undefined;
  return s.stav === 'nejasny' ? { nejasny: s.moznosti } : { hodnota: s.hodnota };
}

/** Sloty, které se mezi dvěma bloky liší hodnotou nebo existencí. */
export function zmenene(a: Blok, b: Blok): SlotId[] {
  const sa = sloty(a);
  const sb = sloty(b);
  const klice = new Set<SlotId>([...sa.keys(), ...sb.keys()]);
  return [...klice].filter((k) => JSON.stringify(jadro(sa.get(k))) !== JSON.stringify(jadro(sb.get(k))));
}

/** Čitelné shrnutí bloku pro tabulkové testy. */
export function shrn(blok: Blok): Record<string, unknown> {
  const h = <T>(s: Slot<T> | null, f: (x: T) => unknown): unknown =>
    s === null ? null : s.stav === 'nejasny' ? { nejasne: s.moznosti.map(f) } : f(s.hodnota);
  return {
    veta: h(blok.veta, (v) => v),
    kdo: h(blok.kdo, (c) => c.id),
    druh: h(blok.druh, (d) => d),
    den: h(blok.den, (d) => d),
    cas: h(blok.cas, (c) => c),
    radky: blok.radky.map((r) => ({
      co: h(r.co, (c) => (c.druh === 'cenik' ? c.polozka.id : `volny:${c.text.toLowerCase()}`)),
      kolik: h(r.kolik, (k) => `${k.tisiciny} ${k.jednotka ?? '-'}`),
      cena: h(r.cena, (c) => `${c.halere}/${c.za}`),
      castka: r.castkaHalere,
    })),
    celkem: blok.celkem,
  };
}
