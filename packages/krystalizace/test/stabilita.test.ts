// Šev 4: proud částečných přepisů → posloupnost stavů slotů.
// Ověřuje ztuhnutí po pauze, opravy jednoho slotu, otázky k nejasným slotům a odolnost
// proti tomu, že rozpoznávač přepisuje starší slova.

import fc from 'fast-check';
import { describe, expect, it } from 'vitest';
import { stabilize, type Stav, type Vstup } from '../src/index.js';
import { tokeny } from '../src/text.js';
import { atomy } from '../src/zarovnani.js';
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
    ['Horáková zítra v osm zaměření', 'ne, vlastně ve čtvrtek', 'den', '2026-11-05'],
    ['Horáková zítra v osm zaměření', 'vlastně teda ve čtvrtek', 'den', '2026-11-05'],
    // review #93: výplň za opravným slovem, „ne X, Y“ bere Y, holé číslo převezme jednotku
    ['vinyl dvacet metrů', 'ne počkej, dvacet dva', 'radky.0.kolik', { tisiciny: 22_000, jednotka: 'm' }],
    ['Horáková, hodina a půl, fakturuj', 'teda počkej, tři hodiny', 'radky.0.kolik', { tisiciny: 3000, jednotka: 'h' }],
    ['Horáková, hodina a půl, fakturuj', 'teda moment, tři hodiny', 'radky.0.kolik', { tisiciny: 3000, jednotka: 'h' }],
    ['laminát dvacet metrů', 'ne dlažba, vinyl', 'radky.0.co', { polozka: { id: 'vinyl' } }],
    ['Horáková, dvě hodiny, fakturuj', 'teda tři', 'radky.0.kolik', { tisiciny: 3000, jednotka: 'h' }],
    ['Horáková, dvě hodiny, fakturuj', 'ne dvě, tři', 'radky.0.kolik', { tisiciny: 3000, jednotka: 'h' }],
    ['Svoboda hodina práce, fakturuj', 'teda dvě hodiny', 'radky.0.kolik', { tisiciny: 2000 }],
  ] as const)('%s → „%s“ změní právě %s', (zacatek, oprava, slot, hodnota) => {
    const { pred, po } = predAPoOprave(zacatek, oprava);
    expect(zmenene(pred.blok, po.blok)).toEqual([slot]);
    const s = sloty(po.blok).get(slot);
    expect(s).toMatchObject({ hodnota });
    expect(s?.oprava).not.toBeNull();
  });

  it('„ne počkej, dvacet dva“ dá 22 m vinylu za 7 700 Kč', () => {
    const { po } = predAPoOprave('vinyl dvacet metrů', 'ne počkej, dvacet dva');
    expect(shrn(po.blok).radky).toEqual([{ co: 'vinyl', kolik: '22000 m', cena: null, castka: 770_000 }]);
  });

  it('volný text za opravou nepřepíše položku z ceníku', () => {
    const { pred, po } = predAPoOprave('vinyl dvacet metrů', 'teda dlažba');
    expect(zmenene(pred.blok, po.blok)).toEqual([]);
    expect(shrn(po.blok).radky).toMatchObject([{ co: 'vinyl', kolik: '20000 m' }]);
    expect(po.blok.zbytek).toContain('dlažba');
  });

  it('„a vlastně lišty…“ není oprava, přidá řádek', () => {
    const { pred, po } = predAPoOprave('vinyl dvacet metrů', 'a vlastně lišty osmnáct běžných metrů');
    expect(zmenene(pred.blok, po.blok)).toEqual(['radky.1.co', 'radky.1.kolik']);
    expect(shrn(po.blok).radky).toMatchObject([{ co: 'vinyl', kolik: '20000 m' }, { co: 'sokl', kolik: '18000 bm' }]);
  });

  it('pauza hned po „teda“ opravu nespotřebuje', () => {
    const { udalosti, cas } = mluv('Horáková, hodina a půl, fakturuj | teda | dvě hodiny');
    const vse = prehraj([...udalosti, { druh: 'ticho', cas: cas + 1000 }]);
    const pred = vse[udalosti.findIndex((u) => u.druh === 'ticho') + 1];
    if (pred === undefined) throw new Error('chybí stav');
    const po = posledni(vse);
    expect(zmenene(pred.blok, po.blok)).toEqual(['radky.0.kolik']);
    expect(shrn(po.blok).radky).toMatchObject([{ kolik: '2000 h' }]);
  });

  it('oprava na stejnou hodnotu nic nezmění', () => {
    const { pred, po } = predAPoOprave('Horáková hodina a půl', 'teda hodina a půl');
    expect(zmenene(pred.blok, po.blok)).toEqual([]);
    expect(po.blok.radky[0]?.kolik?.oprava).toBeNull();
  });
});

/** Celá první nahrávka, domluveno, druhá nahrávka, domluveno. */
function dveNahravky(prvni: string, druha: string): { po1: Stav; po2: Stav } {
  const a = mluv(prvni);
  const b = mluv(druha, a.cas + 500);
  const stavy = prehraj([
    ...a.udalosti,
    { druh: 'domluveno', cas: a.cas + 100 },
    { druh: 'zacatek', cas: a.cas + 400 },
    ...b.udalosti,
    { druh: 'domluveno', cas: b.cas + 100 },
  ]);
  const po1 = stavy[a.udalosti.length + 2];
  if (po1 === undefined) throw new Error('chybí stav');
  return { po1, po2: posledni(stavy) };
}

describe('druhá nahrávka po domluvení', () => {
  it('nová položka přidá řádek a ztuhlý řádek nezmění', () => {
    const { po1, po2 } = dveNahravky('Horáková vinyl dvacet metrů', 'lišty osmnáct běžných metrů');
    expect(zmenene(po1.blok, po2.blok)).toEqual(['radky.1.co', 'radky.1.kolik']);
    expect(shrn(po2.blok).radky).toMatchObject([{ co: 'vinyl', kolik: '20000 m' }, { co: 'sokl', kolik: '18000 bm' }]);
  });

  it('„a ještě doprava“ přidá řádek', () => {
    const { po1, po2 } = dveNahravky('Horáková hodina a půl, fakturuj', 'a ještě doprava');
    expect(zmenene(po1.blok, po2.blok)).toEqual(['radky.1.co']);
    expect(shrn(po2.blok).radky).toMatchObject([{ co: 'prace', kolik: '1500 h' }, { co: 'doprava' }]);
  });

  it('jiné jméno bez opravy nezmění „kdo“ a jde do zbytku', () => {
    const { po1, po2 } = dveNahravky('Horáková hodina a půl, fakturuj', 'Svoboda');
    expect(zmenene(po1.blok, po2.blok)).toEqual([]);
    expect(po2.blok.kdo).toMatchObject({ stav: 'ztuhly', hodnota: { id: 'horakova' } });
    expect(po2.blok.zbytek).toEqual(['Svoboda']);
  });

  it('číslo za novou položkou patří jí, ne staršímu řádku bez množství', () => {
    const { po2 } = dveNahravky('Horáková vinyl, fakturuj', 'soklové lišty osmnáct metrů');
    expect(shrn(po2.blok).radky).toMatchObject([{ co: 'vinyl', kolik: null }, { co: 'sokl', kolik: '18000 m' }]);
  });

  it('explicitní oprava ve druhé nahrávce funguje', () => {
    const { po1, po2 } = dveNahravky('Horáková hodina a půl, fakturuj', 'teda dvě hodiny');
    expect(zmenene(po1.blok, po2.blok)).toEqual(['radky.0.kolik']);
    expect(po2.blok.radky[0]?.kolik).toMatchObject({ hodnota: { tisiciny: 2000 }, oprava: { predchozi: { tisiciny: 1500 } } });
  });
});

/** Řeč do pauzy, pak rozpoznávač pošle revidované texty `pak`, nakonec domluveno. */
function sRevizi(zacatek: string, pak: readonly string[]): Stav {
  const { udalosti, cas } = mluv(`${zacatek} |`);
  let t = cas;
  const dalsi: Vstup[] = pak.map((text) => ({ druh: 'prepis', text, cas: (t += 120) }));
  return posledni(prehraj([...udalosti, ...dalsi, { druh: 'domluveno', cas: t + 100 }]));
}

describe('hranice spotřebované části po revizi rozpoznávačem', () => {
  it('číslice místo číslovek: „hodina a půl“ → „1,5 hodiny“', () => {
    const s = sRevizi('Horáková hodina a půl', [
      'Horáková 1,5 hodiny',
      'Horáková 1,5 hodiny baterie',
      'Horáková 1,5 hodiny baterie čtrnáct',
      'Horáková 1,5 hodiny baterie čtrnáct set',
    ]);
    expect(shrn(s.blok).radky).toMatchObject([{ co: 'prace', kolik: '1500 h' }, { co: 'volny:baterie', cena: '140000/radek' }]);
    expect(s.blok.celkem).toEqual({ halere: 237_500, uplne: true });
  });

  it('doplněná interpunkce neznamená nová slova', () => {
    const s = sRevizi('Horáková vinyl dvacet metrů', [
      'Horáková, vinyl, dvacet metrů. Lišty',
      'Horáková, vinyl, dvacet metrů. Lišty osmnáct běžných metrů',
    ]);
    expect(shrn(s.blok).radky).toMatchObject([{ co: 'vinyl', kolik: '20000 m' }, { co: 'sokl', kolik: '18000 bm' }]);
    expect(s.blok.radky).toHaveLength(2);
  });

  it('„dvacet dva“ → „22“ neztratí další slova', () => {
    const s = sRevizi('vinyl dvacet dva metrů', ['vinyl 22 metrů lišty osmnáct běžných metrů']);
    expect(shrn(s.blok).radky).toMatchObject([{ co: 'vinyl', kolik: '22000 m' }, { co: 'sokl', kolik: '18000 bm' }]);
    expect(s.blok.radky).toHaveLength(2);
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
        { druh: 'zacatek', cas: prvni.cas + 400 },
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
        { druh: 'zacatek', cas: prvni.cas + 400 },
        ...odpoved.udalosti,
        { druh: 'domluveno', cas: odpoved.cas + 100 },
      ]),
    );
    expect(shrn(s.blok).radky).toMatchObject([{ co: 'vinyl', kolik: '22000 m', castka: 770_000 }]);
    expect(s.otazky).toEqual([]);
  });
});

describe('paměť', () => {
  it('stav jde uprostřed nahrávky uložit jako JSON a pokračovat se stejným výsledkem', () => {
    const { udalosti, cas } = mluv('Horáková, hodina a půl | baterie čtrnáct set | teda patnáct set, fakturuj');
    const vse: Vstup[] = [...udalosti, { druh: 'domluveno', cas: cas + 100 }];
    const pulka = Math.floor(vse.length / 2);
    const primo = posledni(prehraj(vse));
    let s: Stav = JSON.parse(JSON.stringify(posledni(prehraj(vse.slice(0, pulka))))) as Stav;
    for (const u of vse.slice(pulka)) s = stabilize(s, u);
    expect(s.blok).toEqual(primo.blok);
    expect(s.otazky).toEqual(primo.otazky);
  });
});

describe('vlastnosti', () => {
  const SLOVA = [
    'Horáková', 'Horákové', 'Svoboda', 'Horák', 'Novákovi', 'vinyl', 'lišty', 'laminát', 'baterie', 'kolínko',
    'dvacet', 'dva', 'tři', 'pět', 'osm', 'čtrnáct', 'set', 'sta', 'tisíc', 'a', 'půl', 'krát', 'metrů', 'běžných',
    'kusy', 'hodina', 'hodiny', 'práce', 'doprava', 'dopravu', 'fakturuj', 'zaměření', 'zítra', 'v', 've', 'středu',
    'po', 'za', 'Kč', '5,20', '1400', '1.400', 'pět,20', ',', 'silikon', 'čtvrtě', 'minut', 'dlažba', 'čtvrt',
    // opravná slova a výplň kolem nich
    'teda', 'ne', 'počkej', 'moment', 'vlastně', 'spíš',
  ];
  /** Slova, za kterými smí ztuhlý slot změnit hodnotu („vlastně“ a „spíš“ samy opravou nejsou). */
  const OPRAVNA = new Set(['teda', 'tedy', 'ne', 'oprava', 'opravuju', 'pardon', 'promin', 'sorry', 'respektive']);

  interface Krok {
    readonly slovo: string;
    readonly pauza: boolean;
    /** Rozpoznávač přepíše jedno dřívější slovo. */
    readonly revize: { readonly kde: number; readonly slovo: string } | null;
  }
  interface Nahravka {
    readonly kroky: readonly Krok[];
    /** Pozdní finální přepis po domluvení: žádný, stejný s tečkou, nebo se slovem navíc. */
    readonly pozdni: null | 'tecka' | string;
  }
  const krok = fc.record({
    slovo: fc.constantFrom(...SLOVA),
    pauza: fc.boolean(),
    revize: fc.option(fc.record({ kde: fc.nat(), slovo: fc.constantFrom(...SLOVA) }), { nil: null }),
  });
  const nahravka = fc.record({
    kroky: fc.array(krok, { minLength: 1, maxLength: 20 }),
    pozdni: fc.option(fc.oneof(fc.constant('tecka'), fc.constantFrom(...SLOVA)), { nil: null }),
  });
  /** Jedna až tři nahrávky (další odpovídají a opravují). */
  const nahravky = fc.array(nahravka, { minLength: 1, maxLength: 3 });

  /** Události; ke každé index nahrávky, do které patří. */
  function udalostiZ(nahr: readonly Nahravka[]): { udalosti: Vstup[]; nahravka: number[] } {
    const udalosti: Vstup[] = [];
    const ktera: number[] = [];
    const pridej = (u: Vstup, n: number): void => {
      udalosti.push(u);
      ktera.push(n);
    };
    let cas = 0;
    nahr.forEach((n, ni) => {
      if (ni > 0) pridej({ druh: 'zacatek', cas }, ni);
      const slova: string[] = [];
      for (const k of n.kroky) {
        if (k.revize !== null && slova.length > 0) slova[k.revize.kde % slova.length] = k.revize.slovo;
        slova.push(k.slovo);
        cas += 150;
        pridej({ druh: 'prepis', text: slova.join(' '), cas }, ni);
        if (k.pauza) {
          cas += 1000;
          pridej({ druh: 'ticho', cas }, ni);
        }
      }
      cas += 100;
      pridej({ druh: 'domluveno', cas }, ni);
      if (n.pozdni !== null) {
        cas += 100;
        const text = n.pozdni === 'tecka' ? `${slova.join(' ')}.` : `${slova.join(' ')} ${n.pozdni}`;
        pridej({ druh: 'prepis', text, cas }, ni);
      }
      cas += 400;
    });
    return { udalosti, nahravka: ktera };
  }

  /**
   * Slova přepisu, která stabilizátor ještě nespotřeboval (čerstvá část). Orákulum čte
   * neprůhlednou paměť a tokenizuje jako modul: jen tak jde poznat, jestli opravné slovo
   * padlo v čerstvé části, a ne v už spotřebované řeči nebo v revizi spotřebovaných slov.
   */
  function cerstva(s: Stav): string[] {
    const t = tokeny(s.pamet.text);
    const a = atomy(t);
    const od = s.pamet.spotrebovano === 0 ? 0 : (a[s.pamet.spotrebovano - 1]?.do ?? t.length);
    return t.slice(od).flatMap((x) => (x.druh === 'slovo' ? [x.klic] : []));
  }

  function opravaVCerstve(a: Stav, b: Stav): boolean {
    return [...cerstva(a), ...cerstva(b)].some((w) => OPRAVNA.has(w));
  }

  it('ztuhlý slot ani prázdný slot dřívější nahrávky se bez opravy v čerstvé řeči nezmění', () => {
    fc.assert(
      fc.property(nahravky, (nahr) => {
        const { udalosti, nahravka: ktera } = udalostiZ(nahr);
        const stavy = prehraj(udalosti);
        // stav po `zacatek` každé další nahrávky: kolik řádků blok měl a ke kterým slotům byla otázka
        let zacatek: Stav | null = null;
        for (let i = 1; i < stavy.length; i++) {
          const a = stavy[i - 1];
          const b = stavy[i];
          const u = udalosti[i - 1];
          if (a === undefined || b === undefined || u === undefined) continue;
          if (u.druh === 'zacatek') {
            zacatek = b;
            continue;
          }
          const kontext = `nahrávka ${ktera[i - 1] ?? 0}, „${b.pamet.text}“`;
          const po = sloty(b.blok);
          const pred = sloty(a.blok);
          for (const [adresa, slot] of pred) {
            if (slot.stav !== 'ztuhly') continue;
            const novy = po.get(adresa);
            if (novy?.stav === 'ztuhly' && JSON.stringify(jadro(novy)) === JSON.stringify(jadro(slot))) continue;
            // změna: jen za opravným slovem v čerstvé řeči a s předchozí hodnotou
            expect(opravaVCerstve(a, b), `${adresa} bez opravy (${kontext})`).toBe(true);
            expect(novy?.oprava, adresa).toEqual({ predchozi: slot.hodnota });
          }
          if (zacatek === null) continue;
          const otazky = new Set(zacatek.otazky.map((o) => o.slot));
          for (let r = 0; r < zacatek.blok.radky.length; r++) {
            for (const cast of ['co', 'kolik', 'cena'] as const) {
              const adresa = `radky.${r}.${cast}` as const;
              if (pred.has(adresa) || !po.has(adresa)) continue;
              // prázdný slot řádku z dřívější nahrávky doplní jen odpověď na otázku nebo oprava
              expect(otazky.has(adresa) || opravaVCerstve(a, b), `${adresa} doplněn bez otázky (${kontext})`).toBe(true);
            }
          }
        }
      }),
      { numRuns: 300 },
    );
  });

  it('náhled částek je vždy v celých haléřích', () => {
    fc.assert(
      fc.property(nahravky, (nahr) => {
        for (const s of prehraj(udalostiZ(nahr).udalosti, KONTEXT)) {
          for (const r of s.blok.radky) if (r.castkaHalere !== null) expect(Number.isSafeInteger(r.castkaHalere)).toBe(true);
          if (s.blok.celkem !== null) expect(Number.isSafeInteger(s.blok.celkem.halere)).toBe(true);
        }
      }),
      { numRuns: 200 },
    );
  });
});

describe('review #93, druhé kolo', () => {
  const radky = (s: Stav): unknown => shrn(s.blok).radky;

  describe('1: odpověď po pauze nesahá na starší řádky', () => {
    it('„a ještě soklové lišty | osmnáct metrů“ dá lištám 18 m, vinyl zůstane bez množství', () => {
      const { po1, po2 } = dveNahravky('Horáková pokládka vinylu', 'a ještě soklové lišty | osmnáct metrů');
      expect(radky(po2)).toMatchObject([
        { co: 'vinyl', kolik: null },
        { co: 'sokl', kolik: '18000 m', castka: 216_000 },
      ]);
      expect(zmenene(po1.blok, po2.blok)).toEqual(['radky.1.co', 'radky.1.kolik']);
    });

    it('ztuhlý vinyl s cenou za řádek nedostane množství lišt', () => {
      const { po2 } = dveNahravky('pokládka vinylu za osm tisíc', 'soklové lišty | osmnáct metrů');
      expect(radky(po2)).toMatchObject([
        { co: 'vinyl', kolik: null, cena: '800000/radek', castka: 800_000 },
        { co: 'sokl', kolik: '18000 m', castka: 216_000 },
      ]);
    });

    it('„pokládka vinylu | dvacet“ nedá množství dopravě', () => {
      const { po2 } = dveNahravky('doprava za tisíc', 'pokládka vinylu | dvacet');
      expect(radky(po2)).toMatchObject([
        { co: 'doprava', kolik: null, cena: '100000/radek', castka: 100_000 },
        { co: 'vinyl', kolik: '20000 -', castka: 700_000 },
      ]);
    });
  });

  describe('2: částka bez opravy nevyplní slot řádku z dřívější nahrávky', () => {
    const VINYL = 'Horáková pokládka vinylu dvacet metrů';

    it.each([
      ['pět set', { co: null, cena: '50000/radek' }],
      ['po sto padesáti', { co: null, cena: '15000/jednotku' }],
    ] as const)('„%s“ nezmění vinyl, přidá řádek s otázkou', (odpoved, novy) => {
      const { po1, po2 } = dveNahravky(VINYL, odpoved);
      expect(po1.blok.radky[0]?.castkaHalere).toBe(700_000);
      expect(radky(po2)).toMatchObject([{ co: 'vinyl', kolik: '20000 m', cena: null, castka: 700_000 }, novy]);
      expect(zmenene(po1.blok, po2.blok).filter((a) => a.startsWith('radky.0.'))).toEqual([]);
      expect(po2.otazky.map((o) => o.slot)).toContain('radky.1.co');
    });

    it('„a ještě pět set za dopravu“ dá dopravě 500 Kč a vinyl nechá', () => {
      const { po2 } = dveNahravky(VINYL, 'a ještě pět set za dopravu');
      expect(radky(po2)).toMatchObject([
        { co: 'vinyl', kolik: '20000 m', cena: null, castka: 700_000 },
        { co: 'doprava', kolik: null, cena: '50000/radek', castka: 50_000 },
      ]);
      expect(po2.blok.celkem).toEqual({ halere: 750_000, uplne: true });
    });

    it('„X za <položka>“ patří následující položce i v jedné nahrávce', () => {
      const s = posledni(prehraj([...mluv('vinyl dvacet metrů pět set za dopravu').udalosti, { druh: 'domluveno', cas: 10_000 }]));
      expect(radky(s)).toMatchObject([
        { co: 'vinyl', kolik: '20000 m', cena: null, castka: 700_000 },
        { co: 'doprava', kolik: null, cena: '50000/radek', castka: 50_000 },
      ]);
    });
  });

  describe('3: číslo rozdělené pauzou', () => {
    it.each([
      ['Horáková baterie čtrnáct | set', [{ co: 'volny:baterie', cena: '140000/radek', castka: 140_000 }]],
      ['doprava za dva | tisíce', [{ co: 'doprava', cena: '200000/radek', castka: 200_000 }]],
      ['vinyl dvacet | dva metrů', [{ co: 'vinyl', kolik: '22000 m', castka: 770_000 }]],
      // hodiny na konci řeči ještě můžou dostat nebo ztratit minuty
      ['Horáková hodina | dvacet práce', [{ co: 'prace', kolik: '1333 h', castka: 86_645 }]],
      ['Horáková dvě hodiny tři | baterie', [{ co: 'prace', kolik: '2000 h' }, { co: 'volny:baterie', kolik: '3000 -' }]],
      ['Horáková dvě hodiny dvacet |', [{ co: 'prace', kolik: '2333 h' }]],
    ] as const)('%s', (veta, ocekavani) => {
      const { udalosti, cas } = mluv(veta);
      const s = posledni(prehraj([...udalosti, { druh: 'domluveno', cas: cas + 100 }]));
      expect(radky(s)).toMatchObject(ocekavani);
    });
  });

  describe('4: pozdní finální přepis po domluvení', () => {
    const { udalosti, cas } = mluv('Horáková pokládka vinylu dvacet metrů');

    it('stejný text s tečkou blok nezdvojí', () => {
      const s = posledni(
        prehraj([...udalosti, { druh: 'domluveno', cas: cas + 100 }, { druh: 'prepis', text: 'Horáková pokládka vinylu dvacet metrů.', cas: cas + 200 }]),
      );
      expect(radky(s)).toMatchObject([{ co: 'vinyl', kolik: '20000 m', castka: 700_000 }]);
      expect(s.blok.radky).toHaveLength(1);
      expect(s.blok.celkem).toEqual({ halere: 700_000, uplne: true });
    });

    it('slovo navíc ve finálním přepisu se zpracuje jako konec téže nahrávky', () => {
      const s = posledni(
        prehraj([
          ...udalosti,
          { druh: 'domluveno', cas: cas + 100 },
          { druh: 'prepis', text: 'Horáková pokládka vinylu dvacet metrů, fakturuj.', cas: cas + 200 },
        ]),
      );
      expect(s.blok.radky).toHaveLength(1);
      expect(s.blok.veta).toMatchObject({ hodnota: 'faktura' });
    });
  });

  describe('5: oprava se dvěma frázemi různé jednotky', () => {
    it('„teda dvě hodiny a tři kusy kolínko“ opraví hodiny a kolínko přidá', () => {
      const s = diktujVse('Horáková tři hodiny práce teda dvě hodiny a tři kusy kolínko');
      expect(radky(s)).toMatchObject([
        { co: 'prace', kolik: '2000 h' },
        { co: 'prechod', kolik: '3000 ks' },
      ]);
      expect(s.blok.radky).toHaveLength(2);
    });

    it('„teda dvě hodiny tři kusy“ opraví jen hodiny; kusy bez položky dají otázku', () => {
      const s = diktujVse('kolínko dva kusy tři hodiny práce teda dvě hodiny tři kusy');
      expect(radky(s)).toMatchObject([
        { co: 'prechod', kolik: '2000 ks' },
        { co: 'prace', kolik: '2000 h' },
        { co: null, kolik: '3000 ks' },
      ]);
      expect(s.otazky).toContainEqual({ slot: 'radky.2.co', text: '3\u00a0ks: co to je?' });
      expect(s.blok.radky[1]?.kolik?.oprava).toEqual({ predchozi: { tisiciny: 3000, jednotka: 'h', cinitele: null } });
    });
  });

  it('6: odvozená věta po domluvení neztuhne, „vyfakturuj“ ji určí', () => {
    const { po2 } = dveNahravky('Horáková vinyl dvacet metrů', 'vyfakturuj');
    expect(po2.blok.veta).toMatchObject({ hodnota: 'faktura' });
    expect(po2.blok.zbytek).toEqual([]);
  });
});

/** Celá věta bez pauz až po domluvení. */
function diktujVse(veta: string): Stav {
  const { udalosti, cas } = mluv(veta);
  return posledni(prehraj([...udalosti, { druh: 'domluveno', cas: cas + 100 }]));
}
