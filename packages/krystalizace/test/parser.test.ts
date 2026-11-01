// Tabulka vět podlaháře: přes rozhraní (proud přepisů → stav) ověřuje parser čísel,
// jednotek, fuzzy shodu lidí a položek a náhled částek. Peníze v haléřích, množství v tisícinách.

import { describe, expect, it } from 'vitest';
import { diktuj, shrn } from './pomocnici.js';

type Ocekavani = Record<string, unknown>;

const r = (co: unknown, kolik: unknown, cena: unknown, castka: number | null): Ocekavani => ({ co, kolik, cena, castka });

const VETY: readonly (readonly [string, Ocekavani])[] = [
  // vize 5.3
  [
    'Horáková, hodina a půl, baterie čtrnáct set, fakturuj.',
    {
      veta: 'faktura',
      kdo: 'horakova',
      radky: [r('prace', '1500 h', null, 97_500), r('volny:baterie', null, '140000/radek', 140_000)],
      celkem: { halere: 237_500, uplne: true },
    },
  ],
  ['dvacet dva metrů vinyl', { veta: 'polozka', radky: [r('vinyl', '22000 m', null, 770_000)] }],
  ['vinyl dvacet dva metrů čtverečních', { radky: [r('vinyl', '22000 m2', null, 770_000)] }],
  ['pokládka vinylu 22 m2', { radky: [r('vinyl', '22000 m2', null, 770_000)] }],
  ['pokládka laminátu čtyři krát tři sedmdesát', { radky: [r('laminat', '14800 -', null, 414_400)] }],
  ['laminát pět dvacet krát tři osmdesát', { radky: [r('laminat', '19760 -', null, 553_280)] }],
  ['laminát pět dvacet na tři osmdesát metrů', { radky: [r('laminat', '19760 m', null, 553_280)] }],
  ['soklové lišty osmnáct běžných metrů', { radky: [r('sokl', '18000 bm', null, 216_000)] }],
  ['lišty dvacet metrů běžných po sto dvacet', { radky: [r('sokl', '20000 bm', '12000/jednotku', 240_000)] }],
  ['práce tři hodiny', { radky: [r('prace', '3000 h', null, 195_000)] }],
  ['dvě hodiny a půl práce', { radky: [r('prace', '2500 h', null, 162_500)] }],
  ['půl hodiny', { radky: [r('prace', '500 h', null, 32_500)] }],
  ['tři čtvrtě hodiny', { radky: [r('prace', '750 h', null, 48_750)] }],
  ['práce dvacet minut', { radky: [r('prace', '333 h', null, 21_645)] }],
  ['hodinu práce', { radky: [r('prace', '1000 h', null, 65_000)] }],
  ['dva a půl tisíce za dopravu', { radky: [r('doprava', null, '250000/radek', 250_000)] }],
  ['doprava pět set', { radky: [r('doprava', null, '50000/radek', 50_000)] }],
  ['baterie dvanáct padesát', { radky: [r('volny:baterie', null, '1250/radek', 1_250)] }],
  ['silikon sto osmdesát', { radky: [r('volny:silikon', null, '18000/radek', 18_000)] }],
  ['lepidlo 1 400 Kč', { radky: [r('volny:lepidlo', null, '140000/radek', 140_000)] }],
  ['lepidlo 1400,-', { radky: [r('volny:lepidlo', null, '140000/radek', 140_000)] }],
  ['lepidlo tisíc čtyři sta korun', { radky: [r('volny:lepidlo', null, '140000/radek', 140_000)] }],
  ['baterie dva tisíce pět set', { radky: [r('volny:baterie', null, '250000/radek', 250_000)] }],
  ['penetrace pět,20 metrů', { radky: [r('penetrace', '5200 m', null, 20_800)] }],
  ['stěrka 5,20 m2', { radky: [r('sterka', '5200 m2', null, 93_600)] }],
  ['stěrka 5 20 metrů', { radky: [r('sterka', '5200 m', null, 93_600)] }],
  ['14 set za demontáž', { radky: [r('demontaz', null, '140000/radek', 140_000)] }],
  ['demontáž koberce dvacet metrů', { radky: [r('demontaz', '20000 m', null, 120_000)] }],
  ['kolínko dva kusy', { radky: [r('prechod', '2000 ks', null, 50_000)] }],
  ['dvě přechodové lišty', { radky: [r('prechod', '2000 -', null, 50_000)] }],
  ['pět kusů kolínko', { radky: [r('prechod', '5000 ks', null, 125_000)] }],
  ['vinyl třicet dva metrů po tři sta osmdesát', { radky: [r('vinyl', '32000 m', '38000/jednotku', 1_216_000)] }],
  ['vinyl dvacet metrů za sedm tisíc', { radky: [r('vinyl', '20000 m', '700000/radek', 700_000)] }],
  ['stěrka tři sta padesát za metr', { radky: [r('sterka', null, '35000/jednotku', null)] }],
  ['dvakrát tři metry vinyl', { radky: [r('vinyl', '6000 m', null, 210_000)] }],
  ['jedna dvacet krát tři metry penetrace', { radky: [r('penetrace', '3600 m', null, 14_400)] }],
  ['vinyl dvacet dva a půl metru', { radky: [r('vinyl', '22500 m', null, 787_500)] }],
  ['laminát 22,5 m2', { radky: [r('laminat', '22500 m2', null, 630_000)] }],
  ['tisíc dvě stě za odvoz', { radky: [r('volny:odvoz', null, '120000/radek', 120_000)] }],
  ['jednadvacet metrů vinyl', { radky: [r('vinyl', '21000 m', null, 735_000)] }],
  ['pětadvacet kusů kolínko', { radky: [r('prechod', '25000 ks', null, 625_000)] }],
  ['pět nula pět metrů penetrace', { radky: [r('penetrace', '5050 m', null, 20_200)] }],
  // review #93: tečka jako oddělovač tisíců jen před jednotkou nebo měnou
  ['lepidlo 1.400 Kč', { radky: [r('volny:lepidlo', null, '140000/radek', 140_000)] }],
  ['penetrace 1.400 metrů', { radky: [r('penetrace', '1400000 m', null, 5_600_000)] }],
  ['stěrka 1.5 m2', { radky: [r('sterka', '1500 m2', null, 27_000)] }],
  ['stěrka 5.20 m2', { radky: [r('sterka', '5200 m2', null, 93_600)] }],
  // review #93: hovorové tvary hodin (minuty → tisíciny hodiny, half-up)
  ['hodinu a čtvrt práce', { radky: [r('prace', '1250 h', null, 81_250)] }],
  ['tři hodiny a čtvrt práce', { radky: [r('prace', '3250 h', null, 211_250)] }],
  ['dvě a čtvrt hodiny práce', { radky: [r('prace', '2250 h', null, 146_250)] }],
  ['hodina dvacet práce', { radky: [r('prace', '1333 h', null, 86_645)] }],
  ['práce dvě hodiny čtyřicet', { radky: [r('prace', '2667 h', null, 173_355)] }],
  ['hodina dvacet metrů vinyl', { radky: [r('prace', '1000 h', null, 65_000), r('vinyl', '20000 m', null, 700_000)] }],
  // review #93: součin rozměrů je množství, ne cena
  ['obývák pět dvacet krát čtyři', { radky: [r('volny:obývák', '20800 m2', null, null)] }],
  ['chodba tři na jedna dvacet', { radky: [r('volny:chodba', '3600 m2', null, null)] }],
  // review #93: „za X“ je cena řádku, „po X“ cena za jednotku; částka bez množství je cena řádku
  ['dvacet metrů vinylu po sto padesáti', { radky: [r('vinyl', '20000 m', '15000/jednotku', 300_000)] }],
  ['doprava 500 Kč', { radky: [r('doprava', null, '50000/radek', 50_000)] }],
  ['doprava pět set korun', { radky: [r('doprava', null, '50000/radek', 50_000)] }],
  // review #93: termínová slova ve faktuře a „za hodinu“
  ['dneska tři hodiny práce, fakturuj', { veta: 'faktura', den: null, druh: null, cas: null, radky: [r('prace', '3000 h', null, 195_000)] }],
  ['Horáková zítra tři hodiny práce, fakturuj', { veta: 'faktura', kdo: 'horakova', den: null, druh: null, radky: [r('prace', '3000 h', null, 195_000)] }],
  ['za hodinu jsem tam', { veta: null, radky: [] }],
  ['Horáková za dvacet minut jsem tam', { kdo: 'horakova', radky: [] }],
  // lidé ve všech pádech
  ['Svobodovi tři hodiny práce, fakturuj', { veta: 'faktura', kdo: 'svoboda', radky: [r('prace', '3000 h', null, 195_000)] }],
  ['pro Horákovou vinyl třicet metrů', { kdo: 'horakova', radky: [r('vinyl', '30000 m', null, 1_050_000)] }],
  ['paní Dvořákové faktura, laminát dvacet čtyři metrů', { veta: 'faktura', kdo: 'dvorakova', radky: [r('laminat', '24000 m', null, 672_000)] }],
  ['Novákovi doprava pět set', { kdo: 'novak', radky: [r('doprava', null, '50000/radek', 50_000)] }],
  ['pana Černého hodina práce', { kdo: 'cerny', radky: [r('prace', '1000 h', null, 65_000)] }],
  ['Horákové vyfakturuj hodinu', { veta: 'faktura', kdo: 'horakova' }],
  ['Horákovi vyfakturuj hodinu', { veta: 'faktura', kdo: 'horak' }],
  ['Jana Horáková faktura', { kdo: 'horakova' }],
  ['Svoboda faktura dvě hodiny', { kdo: 'svoboda' }],
  // víc řádků
  [
    'Horáková vinyl dvacet dva metrů, soklové lišty osmnáct metrů, doprava, fakturuj',
    {
      veta: 'faktura',
      kdo: 'horakova',
      radky: [r('vinyl', '22000 m', null, 770_000), r('sokl', '18000 m', null, 216_000), r('doprava', null, null, null)],
      celkem: { halere: 986_000, uplne: false },
    },
  ],
  // termíny (dnes je pondělí 2. 11. 2026)
  ['Horáková zítra v osm zaměření', { veta: 'termin', kdo: 'horakova', den: '2026-11-03', cas: '08:00', druh: 'zamereni' }],
  ['Svoboda ve středu v půl deváté práce', { veta: 'termin', kdo: 'svoboda', den: '2026-11-04', cas: '08:30', druh: 'prace' }],
  ['termín u Horákové patnáctého v deset', { veta: 'termin', kdo: 'horakova', den: '2026-11-15', cas: '10:00' }],
  ['Novák v pátek ve tři zaměření', { kdo: 'novak', den: '2026-11-06', cas: '15:00', druh: 'zamereni' }],
  ['zaměření Dvořáková pozítří v 7:30', { kdo: 'dvorakova', den: '2026-11-04', cas: '07:30', druh: 'zamereni' }],
  ['Černý v pondělí v osm třicet, práce', { kdo: 'cerny', den: '2026-11-09', cas: '08:30', druh: 'prace' }],
  ['Horáková jednadvacátého v osm zaměření', { kdo: 'horakova', den: '2026-11-21', cas: '08:00' }],
  ['zaměřit u Svobody prvního prosince v devět ráno', { kdo: 'svoboda', den: '2026-12-01', cas: '09:00', druh: 'zamereni' }],
  // review #93: „a půl“ a „a čtvrt“ v čase, řadová číslovka dne bez měsíce
  ['Horáková zítra v osm a půl zaměření', { kdo: 'horakova', den: '2026-11-03', cas: '08:30', druh: 'zamereni' }],
  ['Horáková zítra v osm a čtvrt zaměření', { kdo: 'horakova', den: '2026-11-03', cas: '08:15', druh: 'zamereni' }],
  ['Horáková třicátého prvního v osm zaměření', { kdo: 'horakova', den: '2026-12-31', cas: '08:00' }],
  ['Horáková jedenatřicátého v osm zaměření', { kdo: 'horakova', den: '2026-12-31', cas: '08:00' }],
  ['Horáková třicátého v osm zaměření', { kdo: 'horakova', den: '2026-11-30', cas: '08:00' }],
  ['Horáková dvacátého druhého v osm zaměření', { kdo: 'horakova', den: '2026-11-22', cas: '08:00' }],
  // review #93, druhé kolo
  ['Horáková dvě hodiny tři baterie', { kdo: 'horakova', radky: [r('prace', '2000 h', null, 130_000), r('volny:baterie', '3000 -', null, null)] }],
  ['Horáková zítra v půl jedné zaměření', { den: '2026-11-03', cas: '12:30', druh: 'zamereni' }],
  ['Horáková zítra v půl druhé zaměření', { den: '2026-11-03', cas: '13:30' }],
  ['tisíc sto padesát za odvoz', { radky: [r('volny:odvoz', null, '115000/radek', 115_000)] }],
  ['baterie dva tisíce sto', { radky: [r('volny:baterie', null, '210000/radek', 210_000)] }],
  ['lepidlo po 1.400', { radky: [r('volny:lepidlo', null, '140000/jednotku', 140_000)] }],
  ['odvoz za 1.400', { radky: [r('volny:odvoz', null, '140000/radek', 140_000)] }],
  // „za X“ u ceníkové položky s množstvím: blízko jednotkové ceny je to nejasné
  [
    'pokládka vinylu dvacet metrů za sto padesát',
    { radky: [r('vinyl', '20000 m', { nejasne: ['15000/jednotku', '15000/radek'] }, null)], celkem: { halere: 0, uplne: false } },
  ],
  ['dvacet metrů vinylu za sto padesát', { radky: [r('vinyl', '20000 m', { nejasne: ['15000/jednotku', '15000/radek'] }, null)] }],
  ['pokládka vinylu za sto padesát dvacet metrů', { radky: [r('vinyl', '20000 m', { nejasne: ['15000/jednotku', '15000/radek'] }, null)] }],
  ['vinyl dvacet metrů za tři tisíce', { radky: [r('vinyl', '20000 m', '300000/radek', 300_000)] }],
];

describe('otázky k ceně', () => {
  it('„za X“ blízko jednotkové ceny se zeptá, jestli je to za jednotku', () => {
    const { otazky } = diktuj('pokládka vinylu dvacet metrů za sto padesát');
    expect(otazky).toContainEqual({ slot: 'radky.0.cena', text: 'Pokládka vinylu: 150 Kč za m², nebo 150 Kč celkem?' });
  });

  it('„práce za hodinu šest set“ se zeptá na počet hodin', () => {
    const { blok, otazky } = diktuj('práce za hodinu šest set');
    expect(shrn(blok).radky).toMatchObject([r('prace', null, '60000/jednotku', null)]);
    expect(otazky).toContainEqual({ slot: 'radky.0.kolik', text: 'Práce: kolik h?' });
  });
});

describe('parser vět podlaháře', () => {
  it('má aspoň 40 vět', () => {
    expect(VETY.length).toBeGreaterThanOrEqual(40);
  });

  it.each(VETY)('%s', (veta, ocekavani) => {
    const stav = diktuj(veta);
    expect(shrn(stav.blok)).toMatchObject(ocekavani);
  });

  it('náhled částek jsou celé haléře', () => {
    for (const [veta] of VETY) {
      const { blok } = diktuj(veta);
      for (const radek of blok.radky) {
        if (radek.castkaHalere !== null) expect(Number.isInteger(radek.castkaHalere)).toBe(true);
      }
      if (blok.celkem !== null) expect(Number.isInteger(blok.celkem.halere)).toBe(true);
    }
  });
});
