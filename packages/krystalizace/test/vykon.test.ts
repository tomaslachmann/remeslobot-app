// Výkon: firma s 206 lidmi a 309 položkami ceníku, 72 slov bez pauzy, přepis slovo po slově.
// Rozpoznávač posílá celý dosavadní text, takže poslední události jsou nejdražší.

import { describe, expect, it } from 'vitest';
import { stabilize, zacni, type Clovek, type Kontext, type PolozkaCeniku, type Stav } from '../src/index.js';

const JMENA = ['Jana', 'Petr', 'Eva', 'Tomáš', 'Jiří', 'Marie', 'Pavel', 'Lucie', 'Martin', 'Hana', 'Josef', 'Lenka', 'Karel', 'Věra', 'Jan'];
const PRIJMENI = [
  'Horáková', 'Svoboda', 'Dvořáková', 'Novák', 'Černý', 'Procházka', 'Kučera', 'Veselý', 'Krejčí', 'Marek',
  'Němec', 'Pokorný', 'Pospíšil', 'Hájek', 'Jelínek', 'Král', 'Růžička', 'Beneš', 'Fiala', 'Sedláček',
  'Doležal', 'Zeman', 'Kolář', 'Navrátil', 'Čermák', 'Vaněk', 'Urban', 'Blažek', 'Kříž', 'Kovář',
  'Bartoš', 'Vlček', 'Polák', 'Musil', 'Kopecký', 'Šimek', 'Konečný', 'Malý', 'Holub', 'Štěpánek',
];
const MATERIALY = [
  'vinylu', 'laminátu', 'dlažby', 'obkladu', 'parket', 'koberce', 'linolea', 'korku', 'marmolea', 'kamene',
  'mozaiky', 'teraca', 'stěrky', 'penetrace', 'lepidla', 'podložky', 'izolace', 'hydroizolace', 'sádrokartonu',
  'omítky', 'malby', 'tapety', 'silikonu', 'spárovačky', 'lišty', 'prahu', 'schodu', 'soklu', 'rohu', 'profilu',
  'dveří', 'zárubně', 'okna', 'parapetu', 'potrubí', 'baterie', 'umyvadla', 'záchodu', 'vany', 'sprchy',
];
const CINNOSTI = ['pokládka', 'demontáž', 'montáž', 'broušení', 'oprava', 'dodávka', 'odvoz', 'příprava'];
const JEDNOTKY = ['m2', 'bm', 'ks', 'h'] as const;

function kontext(): Kontext {
  const lide: Clovek[] = [];
  for (let i = 0; lide.length < 206; i++) {
    const jmeno = JMENA[i % JMENA.length] ?? 'Jan';
    const prijmeni = PRIJMENI[Math.floor(i / JMENA.length) % PRIJMENI.length] ?? 'Novák';
    lide.push({ id: `c${i}`, jmeno: `${jmeno} ${prijmeni}` });
  }
  const cenik: PolozkaCeniku[] = [{ id: 'prace', nazev: 'práce', jednotka: 'h', cenaHalere: 65_000 }];
  for (let i = 0; cenik.length < 309; i++) {
    const cinnost = CINNOSTI[i % CINNOSTI.length] ?? 'montáž';
    const material = MATERIALY[Math.floor(i / CINNOSTI.length) % MATERIALY.length] ?? 'vinylu';
    cenik.push({ id: `p${i}`, nazev: `${cinnost} ${material}`, jednotka: JEDNOTKY[i % JEDNOTKY.length] ?? 'ks', cenaHalere: 10_000 + i * 100 });
  }
  return { dnes: '2026-11-02', lide, cenik };
}

const VETA = [
  'Horáková', 'pokládka', 'vinylu', 'dvacet', 'dva', 'metrů', 'čtverečních', 'demontáž', 'koberce', 'dvacet',
  'metrů', 'penetrace', 'pět', 'dvacet', 'krát', 'tři', 'osmdesát', 'stěrky', 'čtrnáct', 'metrů', 'soklové',
  'lišty', 'osmnáct', 'běžných', 'metrů', 'po', 'sto', 'dvaceti', 'přechodová', 'lišta', 'dva', 'kusy',
  'baterie', 'čtrnáct', 'set', 'silikon', 'sto', 'osmdesát', 'práce', 'hodina', 'a', 'půl', 'doprava', 'pět',
  'set', 'odvoz', 'tisíc', 'dvě', 'stě', 'lepidlo', 'dva', 'a', 'půl', 'tisíce', 'montáž', 'prahu', 'tři',
  'kusy', 'broušení', 'parket', 'třicet', 'metrů', 'podložky', 'dvacet', 'dva', 'metrů', 'izolace', 'deset',
  'metrů', 'tři', 'hodiny', 'fakturuj',
];

describe('výkon', () => {
  it('poslední události 72slovné nahrávky jsou pod 10 ms (měřeno ve V8)', () => {
    expect(VETA.length).toBe(72);
    const k = kontext();
    expect(k.lide.length).toBe(206);
    expect(k.cenik.length).toBe(309);

    const behy: number[][] = [];
    for (let beh = 0; beh < 5; beh++) {
      let stav: Stav = zacni(k);
      const casy: number[] = [];
      let text = '';
      VETA.forEach((slovo, i) => {
        text = text === '' ? slovo : `${text} ${slovo}`;
        const t0 = performance.now();
        stav = stabilize(stav, { druh: 'prepis', text, cas: (i + 1) * 120 });
        casy.push(performance.now() - t0);
      });
      behy.push(casy);
      expect(stav.blok.radky.length).toBeGreaterThan(5);
    }
    // první běh zahřívá JIT; bere se medián posledních deseti událostí z dalších běhů
    const posledni = behy.slice(1).flatMap((c) => c.slice(-10)).sort((a, b) => a - b);
    const median = posledni[Math.floor(posledni.length / 2)] ?? Infinity;
    const nejhorsi = posledni[posledni.length - 1] ?? Infinity;
    console.log(`výkon: medián posledních 10 událostí ${median.toFixed(2)} ms, nejhorší ${nejhorsi.toFixed(2)} ms`);
    expect(median).toBeLessThan(10);
  });
});
