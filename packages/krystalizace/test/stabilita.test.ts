// Šev 4: proud částečných přepisů → posloupnost stavů slotů.
// Ověřuje ztuhnutí po pauze, opravy jednoho slotu, otázky k nejasným slotům a odolnost
// proti tomu, že rozpoznávač přepisuje starší slova.

import fc from 'fast-check';
import { describe, expect, it } from 'vitest';
import type { Stav, Vstup } from '../src/index.js';
import { DVE_HORAKOVE, KONTEXT, jadro, mluv, prehraj, sloty, shrn, zmenene } from './pomocnici.js';

function posledni(stavy: readonly Stav[]): Stav {
  const s = stavy[stavy.length - 1];
  if (s === undefined) throw new Error('žádný stav');
  return s;
}

/** Stav po první části (těsně po pauze) a po celé řeči, která pokračuje opravou. */
function predAPoOprave(zacatek: string, oprava: string): { pred: Stav; po: Stav; vse: Stav[] } {
  const { udalosti, cas } = mluv(`${zacatek} | ${oprava}`);
  const vse = prehraj([...udalosti, { druh: 'ticho', cas: cas + 1000 }]);
  const pauza = udalosti.findIndex((u) => u.druh === 'ticho');
  return { pred: vse[pauza + 1] ?? posledni(vse), po: posledni(vse), vse };
}

describe('ztuhnutí', () => {
  it('slot je kandidát, dokud řemeslník mluví, a ztuhne po pauze', () => {
    const stavy = prehraj([
      { druh: 'prepis', text: 'Horáková', cas: 100 },
      { druh: 'ticho', cas: 500 },
      { druh: 'ticho', cas: 1000 },
    ]);
    expect(stavy[1]?.blok.kdo?.stav).toBe('kandidat');
    expect(stavy[2]?.blok.kdo?.stav).toBe('kandidat');
    expect(stavy[3]?.blok.kdo?.stav).toBe('ztuhly');
  });

  it('pauzu pozná i z mezery před dalším přepisem', () => {
    const stavy = prehraj([
      { druh: 'prepis', text: 'Horáková', cas: 100 },
      { druh: 'prepis', text: 'Horáková vinyl', cas: 1500 },
    ]);
    expect(posledni(stavy).blok.kdo?.stav).toBe('ztuhly');
    expect(posledni(stavy).blok.radky[0]?.co?.stav).toBe('kandidat');
  });

  it('nejasný slot po pauze neztuhne', () => {
    const stavy = prehraj(mluv('Horáková |').udalosti, DVE_HORAKOVE);
    const kdo = posledni(stavy).blok.kdo;
    expect(kdo?.stav).toBe('nejasny');
    expect(kdo?.stav === 'nejasny' ? kdo.moznosti.map((c) => c.id) : []).toEqual(['horakova', 'horakova-marie']);
  });

  it('přepsání už ztuhlých slov rozpoznávačem nic nezmění', () => {
    const stavy = prehraj([
      { druh: 'prepis', text: 'Horák', cas: 100 },
      { druh: 'ticho', cas: 1200 },
      { druh: 'prepis', text: 'Horáková vinyl dvacet metrů', cas: 1300 },
    ]);
    expect(stavy[2]?.blok.kdo).toMatchObject({ stav: 'ztuhly', hodnota: { id: 'horak' } });
    expect(posledni(stavy).blok.kdo).toEqual(stavy[2]?.blok.kdo);
    expect(shrn(posledni(stavy).blok).radky).toMatchObject([{ co: 'vinyl', kolik: '20000 m' }]);
  });

  it('jiný člověk bez opravy ztuhlého „kdo“ nezmění a jde do zbytku', () => {
    const { udalosti } = mluv('Horáková vinyl | Svoboda');
    const s = posledni(prehraj(udalosti));
    expect(s.blok.kdo).toMatchObject({ stav: 'ztuhly', hodnota: { id: 'horakova' } });
    expect(s.blok.zbytek).toEqual(['Svoboda']);
  });

  it('volný text počká přes pauzu na své číslo', () => {
    const s = posledni(prehraj(mluv('baterie | čtrnáct set').udalosti));
    expect(shrn(s.blok).radky).toMatchObject([{ co: 'volny:baterie', cena: '140000/radek' }]);
  });
});

describe('oprava', () => {
  it('„teda dvě hodiny“ změní jen slot hodin a ukáže předchozí hodnotu', () => {
    const { pred, po } = predAPoOprave('Horáková, hodina a půl, baterie čtrnáct set, fakturuj', 'teda dvě hodiny');
    expect(pred.blok.radky[0]?.kolik?.stav).toBe('ztuhly');
    expect(zmenene(pred.blok, po.blok)).toEqual(['radky.0.kolik']);
    const kolik = po.blok.radky[0]?.kolik;
    expect(kolik).toMatchObject({ hodnota: { tisiciny: 2000, jednotka: 'h' }, oprava: { predchozi: { tisiciny: 1500, jednotka: 'h' } } });
    expect(po.blok.celkem).toEqual({ halere: 130_000 + 140_000, uplne: true });
  });

  it('během „teda dvě…“ nic jiného nebliká', () => {
    const { pred, vse } = predAPoOprave('Horáková, hodina a půl, baterie čtrnáct set, fakturuj', 'teda dvě hodiny');
    const iPred = vse.indexOf(pred);
    for (const s of vse.slice(iPred)) {
      const zmeny = zmenene(pred.blok, s.blok);
      expect(zmeny.every((z) => z === 'radky.0.kolik')).toBe(true);
    }
  });

  it.each([
    ['Horák, vinyl dvacet metrů', 'ne Horák, Horáková', 'kdo', { id: 'horakova' }],
    ['Horák, vinyl dvacet metrů', 'teda Horáková', 'kdo', { id: 'horakova' }],
    ['vinyl dvacet metrů, baterie čtrnáct set', 'teda baterie patnáct set', 'radky.1.cena', { halere: 150_000 }],
    ['vinyl dvacet metrů, lišty osmnáct běžných metrů', 'ne vinyl, laminát', 'radky.0.co', { polozka: { id: 'laminat' } }],
    ['vinyl dvacet metrů, lišty osmnáct běžných metrů', 'ne dvacet, dvacet čtyři metrů', 'radky.0.kolik', { tisiciny: 24_000 }],
    ['vinyl dvacet metrů, soklové lišty osmnáct metrů', 'teda devatenáct běžných metrů', 'radky.1.kolik', { tisiciny: 19_000 }],
    ['Horáková zítra v osm zaměření', 'teda v devět', 'cas', '09:00'],
    ['Horáková zítra v osm zaměření', 'vlastně ve čtvrtek', 'den', '2026-11-05'],
    ['Svoboda hodina práce, fakturuj', 'teda dvě hodiny', 'radky.0.kolik', { tisiciny: 2000 }],
  ] as const)('%s → „%s“ změní právě %s', (zacatek, oprava, slot, hodnota) => {
    const { pred, po } = predAPoOprave(zacatek, oprava);
    expect(zmenene(pred.blok, po.blok)).toEqual([slot]);
    const s = sloty(po.blok).get(slot);
    expect(s).toMatchObject({ hodnota });
    expect(s?.oprava).not.toBeNull();
  });

  it('oprava na stejnou hodnotu nic nezmění', () => {
    const { pred, po } = predAPoOprave('Horáková hodina a půl', 'teda hodina a půl');
    expect(zmenene(pred.blok, po.blok)).toEqual([]);
    expect(po.blok.radky[0]?.kolik?.oprava).toBeNull();
  });
});

describe('nejasný slot a otázky', () => {
  it('nejasný slot zůstane označený a po domluvení vznikne jedna otázka', () => {
    const { udalosti, cas } = mluv('Horáková vinyl dvacet metrů | fakturuj');
    const stavy = prehraj(
      [...udalosti, { druh: 'domluveno', cas: cas + 100 }, { druh: 'ticho', cas: cas + 2000 }, { druh: 'ticho', cas: cas + 5000 }],
      DVE_HORAKOVE,
    );
    for (const s of stavy.slice(0, udalosti.length + 1)) expect(s.otazky).toEqual([]);
    for (const s of stavy.slice(udalosti.length + 1)) {
      expect(s.blok.kdo?.stav).toBe('nejasny');
      expect(s.otazky).toEqual([{ slot: 'kdo', text: 'Jana Horáková, nebo Marie Horáková?' }]);
    }
  });

  it('nejasná položka dá jednu otázku k tomu řádku', () => {
    const { udalosti, cas } = mluv('lišty dvacet');
    const s = posledni(prehraj([...udalosti, { druh: 'domluveno', cas: cas + 100 }]));
    expect(s.otazky).toEqual([{ slot: 'radky.0.co', text: '20: Soklové lišty, nebo přechodová lišta?' }]);
  });

  it('chybějící údaje dají nejvýš jednu otázku na slot', () => {
    const { udalosti, cas } = mluv('faktura, vinyl, baterie, doprava pět set | zaměření');
    const s = posledni(prehraj([...udalosti, { druh: 'domluveno', cas: cas + 100 }]));
    const adresy = s.otazky.map((o) => o.slot);
    expect(new Set(adresy).size).toBe(adresy.length);
    expect(adresy).toContain('kdo');
    expect(adresy).toContain('radky.0.kolik');
  });

  it('odpověď po domluvení doplní nejasný slot a otázka zmizí', () => {
    const prvni = mluv('Horáková vinyl dvacet metrů fakturuj');
    const odpoved = mluv('Jana', prvni.cas + 500);
    const stavy = prehraj(
      [
        ...prvni.udalosti,
        { druh: 'domluveno', cas: prvni.cas + 100 },
        ...odpoved.udalosti,
        { druh: 'domluveno', cas: odpoved.cas + 100 },
      ],
      DVE_HORAKOVE,
    );
    const s = posledni(stavy);
    expect(s.blok.kdo).toMatchObject({ stav: 'ztuhly', hodnota: { id: 'horakova' } });
    expect(s.otazky).toEqual([]);
    expect(shrn(s.blok).radky).toMatchObject([{ co: 'vinyl', kolik: '20000 m' }]);
  });

  it('odpověď s číslem doplní chybějící množství', () => {
    const prvni = mluv('Svoboda faktura vinyl');
    const odpoved = mluv('dvacet dva metrů', prvni.cas + 500);
    const s = posledni(
      prehraj([
        ...prvni.udalosti,
        { druh: 'domluveno', cas: prvni.cas + 100 },
        ...odpoved.udalosti,
        { druh: 'domluveno', cas: odpoved.cas + 100 },
      ]),
    );
    expect(shrn(s.blok).radky).toMatchObject([{ co: 'vinyl', kolik: '22000 m', castka: 770_000 }]);
    expect(s.otazky).toEqual([]);
  });
});

describe('vlastnosti', () => {
  const SLOVA = [
    'Horáková', 'Horákové', 'Svoboda', 'Horák', 'Novákovi', 'vinyl', 'lišty', 'laminát', 'baterie', 'kolínko',
    'dvacet', 'dva', 'tři', 'pět', 'osm', 'čtrnáct', 'set', 'sta', 'tisíc', 'a', 'půl', 'krát', 'metrů', 'běžných',
    'kusy', 'hodina', 'hodiny', 'práce', 'doprava', 'fakturuj', 'zaměření', 'zítra', 'v', 've', 'středu', 'po',
    'za', 'Kč', '5,20', '1400', 'pět,20', ',', 'silikon', 'čtvrtě', 'minut',
  ];
  const krok = fc.record({
    slovo: fc.constantFrom(...SLOVA),
    pauza: fc.boolean(),
    /** Rozpoznávač přepíše jedno dřívější slovo. */
    revize: fc.option(fc.record({ kde: fc.nat(), slovo: fc.constantFrom(...SLOVA) }), { nil: null }),
  });

  function udalostiZ(kroky: readonly { slovo: string; pauza: boolean; revize: { kde: number; slovo: string } | null }[]): Vstup[] {
    const slova: string[] = [];
    const vysledek: Vstup[] = [];
    let cas = 0;
    for (const k of kroky) {
      if (k.revize !== null && slova.length > 0) slova[k.revize.kde % slova.length] = k.revize.slovo;
      slova.push(k.slovo);
      cas += 150;
      vysledek.push({ druh: 'prepis', text: slova.join(' '), cas });
      if (k.pauza) {
        cas += 1000;
        vysledek.push({ druh: 'ticho', cas });
      }
    }
    vysledek.push({ druh: 'domluveno', cas: cas + 100 });
    return vysledek;
  }

  it('ztuhlý slot se bez opravy v žádném dalším stavu nezmění', () => {
    fc.assert(
      fc.property(fc.array(krok, { minLength: 1, maxLength: 30 }), (kroky) => {
        const stavy = prehraj(udalostiZ(kroky));
        for (let i = 1; i < stavy.length; i++) {
          const a = stavy[i - 1];
          const b = stavy[i];
          if (a === undefined || b === undefined) continue;
          const pred = sloty(a.blok);
          const po = sloty(b.blok);
          for (const [adresa, slot] of pred) {
            if (slot.stav !== 'ztuhly') continue;
            const novy = po.get(adresa);
            expect(novy?.stav, adresa).toBe('ztuhly');
            expect(jadro(novy), adresa).toEqual(jadro(slot));
          }
        }
      }),
      { numRuns: 300 },
    );
  });

  it('náhled částek je vždy v celých haléřích', () => {
    fc.assert(
      fc.property(fc.array(krok, { minLength: 1, maxLength: 30 }), (kroky) => {
        for (const s of prehraj(udalostiZ(kroky), KONTEXT)) {
          for (const r of s.blok.radky) if (r.castkaHalere !== null) expect(Number.isSafeInteger(r.castkaHalere)).toBe(true);
          if (s.blok.celkem !== null) expect(Number.isSafeInteger(s.blok.celkem.halere)).toBe(true);
        }
      }),
      { numRuns: 200 },
    );
  });
});
