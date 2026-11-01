// Parser českých čísel a jednotek nad tokeny. Všechny hodnoty jsou v tisícinách (celá čísla).

import type { Jednotka } from './typy.js';
import { slovo, type Token } from './text.js';
import { nasobTisiciny } from './penize.js';

const JEDNOTKY: Readonly<Record<string, number>> = {
  nula: 0,
  jedna: 1, jeden: 1, jedno: 1, jednu: 1, jednoho: 1, jedne: 1, jednom: 1, jednim: 1,
  dva: 2, dve: 2, dvou: 2, dvema: 2,
  tri: 3, trech: 3, trem: 3, tremi: 3,
  ctyri: 4, ctyr: 4, ctyrech: 4, ctyrem: 4, ctyrmi: 4,
  pet: 5, peti: 5, sest: 6, sesti: 6, sedm: 7, sedmi: 7, osm: 8, osmi: 8, devet: 9, deviti: 9,
};

const NACTKA: Readonly<Record<string, number>> = {
  deset: 10, jedenact: 11, dvanact: 12, trinact: 13, ctrnact: 14, patnact: 15,
  sestnact: 16, sedmnact: 17, osmnact: 18, devatenact: 19,
};

const DESITKY: Readonly<Record<string, number>> = {
  dvacet: 20, tricet: 30, ctyricet: 40, padesat: 50, sedesat: 60, sedmdesat: 70,
  osmdesat: 80, devadesat: 90,
};

const STO = new Set(['sto', 'sta', 'ste', 'set', 'stech', 'stum', 'stu', 'stovky', 'stovek']);
const TISIC = new Set(['tisic', 'tisice', 'tisicu', 'tisici', 'tisicich', 'tisicem', 'tisicovek']);
const KRAT = new Set(['krat', 'x', '×']);

/** Předpony pro „dvakrát“, „třikrát“… */
const NASOBKY: Readonly<Record<string, number>> = {
  dva: 2, dvoj: 2, tri: 3, troj: 3, ctyri: 4, pet: 5, sest: 6, sedm: 7, osm: 8, devet: 9, deset: 10,
};

/** Číslovka ve druhém nebo šestém pádě, i s „-i“ („pěti“, „dvaceti“). */
function slovniHodnota(klic: string): { hodnota: number; uroven: 'jednotky' | 'nactka' | 'desitky' } | null {
  const j = JEDNOTKY[klic];
  if (j !== undefined) return { hodnota: j, uroven: 'jednotky' };
  const n = NACTKA[klic] ?? NACTKA[klic.replace(/i$/, '')];
  if (n !== undefined) return { hodnota: n, uroven: 'nactka' };
  const d = DESITKY[klic] ?? DESITKY[klic.replace(/i$/, '')];
  if (d !== undefined) return { hodnota: d, uroven: 'desitky' };
  // „dvaadvacet“, „jednadvacet“, „pětadvacet“
  const slozene = /^(jedn|dva|tri|ctyri|pet|sest|sedm|osm|devet)a([a-z]+?)i?$/.exec(klic);
  if (slozene) {
    const jed = slozene[1] === 'jedn' ? 1 : JEDNOTKY[slozene[1] ?? ''];
    const des = DESITKY[slozene[2] ?? ''];
    if (jed !== undefined && des !== undefined) return { hodnota: des + jed, uroven: 'jednotky' };
  }
  return null;
}

type Uroven = 'nic' | 'jednotky' | 'nactka' | 'desitky' | 'cifra' | 'sto' | 'tisic' | 'zlomek';

interface Cislo {
  /** Tisíciny. */
  readonly hodnota: number;
  readonly konec: number;
  readonly uroven: Uroven;
  /** Obsahuje „set“ nebo „tisíc“: spíš peníze než množství. */
  readonly penezni: boolean;
  /** Celé číslo pod sto bez násobitelů, může být celou částí „pět dvacet“. */
  readonly jednoduche: boolean;
  /** „dvakrát“: hned za ním čeká činitel. */
  readonly nasobek: boolean;
}

/** Za „a“: „půl“ (0,5), „čtvrt“ (0,25), „tři čtvrtě“ (0,75). */
function zlomekZaA(tokeny: readonly Token[], i: number): { tisiciny: number; konec: number } | null {
  const k = slovo(tokeny[i]);
  if (k === 'pul') return { tisiciny: 500, konec: i + 1 };
  if (k === 'ctvrt') return { tisiciny: 250, konec: i + 1 };
  if (k === 'tri' && slovo(tokeny[i + 1]) === 'ctvrte') return { tisiciny: 750, konec: i + 2 };
  return null;
}

/** Jedna číslovka bez hovorových desetin („dva a půl tisíce“, „čtrnáct set“, „1 400“). */
function zaklad(tokeny: readonly Token[], i: number): Cislo | null {
  let tisice = 0;
  let akt = 0;
  let uroven: Uroven = 'nic';
  let penezni = false;
  let zlomek = false;
  let j = i;
  for (;;) {
    const t = tokeny[j];
    if (t === undefined) break;
    if (t.druh === 'cislo') {
      if (uroven !== 'nic' && !(uroven === 'tisic' && t.cele && t.hodnota < 1_000_000)) break;
      let hodnota = t.hodnota;
      j++;
      // „1 400“, „12 500“: skupiny po třech cifrách
      while (true) {
        const dalsi = tokeny[j];
        if (dalsi === undefined || dalsi.druh !== 'cislo') break;
        const minula = tokeny[j - 1];
        if (minula === undefined || minula.druh !== 'cislo' || !minula.cele || minula.cifer > 3) break;
        if (!dalsi.cele || dalsi.cifer !== 3) break;
        hodnota = (hodnota / 1000) * 1_000_000 + dalsi.hodnota;
        j++;
      }
      akt += hodnota;
      if (!t.cele) zlomek = true;
      uroven = 'cifra';
      continue;
    }
    const k = slovo(t);
    if (k === null) break;
    const s = slovniHodnota(k);
    if (s !== null) {
      // „dvaadvacet“ se chová jako desítky, ale dál už nic nepřibere
      const slozene = s.uroven === 'jednotky' && s.hodnota > 9;
      const smi =
        s.uroven === 'jednotky' && !slozene
          ? uroven === 'nic' || uroven === 'desitky' || uroven === 'sto' || uroven === 'tisic'
          : uroven === 'nic' || uroven === 'sto' || uroven === 'tisic';
      if (!smi) break;
      akt += s.hodnota * 1000;
      uroven = s.uroven;
      j++;
      continue;
    }
    if (STO.has(k)) {
      // „sto“ samo, i za tisíci („tisíc sto padesát“, „dva tisíce sto“)
      if ((uroven === 'nic' || (uroven === 'tisic' && akt === 0)) && (k === 'sto' || k === 'stu' || k === 'stovky')) {
        akt = 100_000;
      } else if (
        (uroven === 'jednotky' || uroven === 'nactka' || uroven === 'desitky' || uroven === 'cifra') &&
        akt > 0 &&
        akt < 100_000
      ) {
        akt *= 100;
      } else break;
      uroven = 'sto';
      penezni = true;
      j++;
      continue;
    }
    if (TISIC.has(k)) {
      if (uroven === 'nic') tisice = 1_000_000;
      else if (uroven !== 'tisic' && akt > 0 && akt < 1_000_000) {
        tisice = akt * 1000;
        akt = 0;
      } else break;
      uroven = 'tisic';
      penezni = true;
      j++;
      continue;
    }
    if (k === 'pul' && uroven === 'nic') {
      // „v půl deváté“ řeší parser času, sem se nedostane
      akt = 500;
      uroven = 'zlomek';
      zlomek = true;
      j++;
      continue;
    }
    if (k === 'ctvrt' && uroven === 'nic') {
      akt = 250;
      uroven = 'zlomek';
      zlomek = true;
      j++;
      continue;
    }
    if ((k === 'ctvrte' || k === 'ctvrti') && uroven === 'jednotky' && akt <= 4000) {
      akt = akt / 4;
      uroven = 'zlomek';
      zlomek = true;
      j++;
      continue;
    }
    const dil = k === 'a' ? zlomekZaA(tokeny, j + 1) : null;
    if (dil !== null && (uroven === 'jednotky' || uroven === 'nactka' || uroven === 'desitky' || uroven === 'cifra')) {
      akt += dil.tisiciny;
      uroven = 'zlomek';
      zlomek = true;
      j = dil.konec;
      // „dva a půl tisíce“, „dva a čtvrt tisíce“
      const dalsi = slovo(tokeny[j]);
      if (dalsi !== null && TISIC.has(dalsi)) {
        tisice = akt * 1000;
        akt = 0;
        uroven = 'tisic';
        penezni = true;
        j++;
      }
      continue;
    }
    const nasobek = /^([a-z]+?)krat$/.exec(k);
    if (nasobek && uroven === 'nic') {
      const n = NASOBKY[nasobek[1] ?? ''];
      if (n !== undefined) {
        return { hodnota: n * 1000, konec: j + 1, uroven: 'jednotky', penezni: false, jednoduche: false, nasobek: true };
      }
    }
    break;
  }
  if (j === i) return null;
  const hodnota = tisice + akt;
  const jednoduche =
    !zlomek &&
    !penezni &&
    hodnota % 1000 === 0 &&
    hodnota < 100_000 &&
    (uroven === 'jednotky' || uroven === 'nactka' || uroven === 'desitky' || uroven === 'cifra');
  return { hodnota, konec: j, uroven, penezni, jednoduche, nasobek: false };
}

/**
 * Číslo včetně hovorových desetin: „pět dvacet“ = 5,20, „tři osmdesát“ = 3,80,
 * „pět,20“ = 5,20, „pět nula pět“ = 5,05.
 */
export function cislo(tokeny: readonly Token[], i: number): Cislo | null {
  const a = zaklad(tokeny, i);
  if (a === null || !a.jednoduche) return a;
  const t = tokeny[a.konec];
  // „pět,20“: rozpoznávač slepil slovo a číslice
  if (t !== undefined && t.druh === 'desetinna') {
    const b = tokeny[a.konec + 1];
    if (b !== undefined && b.druh === 'cislo' && b.cele && b.cifer <= 3) {
      const desetiny = Number(b.klic.padEnd(3, '0').slice(0, 3));
      return { ...a, hodnota: a.hodnota + desetiny, konec: a.konec + 2, jednoduche: false };
    }
    return a;
  }
  if (t === undefined) return a;
  // „pět nula pět“
  if (slovo(t) === 'nula') {
    const b = zaklad(tokeny, a.konec + 1);
    if (b !== null && b.jednoduche && b.hodnota > 0 && b.hodnota < 10_000) {
      return { ...a, hodnota: a.hodnota + b.hodnota / 100, konec: b.konec, jednoduche: false };
    }
    return a;
  }
  const b = zaklad(tokeny, a.konec);
  if (b === null || !b.jednoduche || b.hodnota < 10_000 || b.hodnota > 99_000) return a;
  // za druhou částí nesmí být „set“ ani „tisíc“ (to by byla jiná číslovka)
  if (t.druh === 'cislo' && t.cifer !== 2) return a;
  return { ...a, hodnota: a.hodnota + b.hodnota / 100, konec: b.konec, jednoduche: false };
}

const SLOVA_JEDNOTEK: Readonly<Record<string, Jednotka | 'kc' | 'min' | 'ctverecni' | 'bezny'>> = {
  h: 'h', hod: 'h', hodina: 'h', hodiny: 'h', hodin: 'h', hodinu: 'h', hodinou: 'h', hodinach: 'h',
  hodinami: 'h', hodinka: 'h', hodinky: 'h', hodinek: 'h', hodinku: 'h', hodky: 'h', hodek: 'h',
  ks: 'ks', kus: 'ks', kusy: 'ks', kusu: 'ks', kusech: 'ks', kusum: 'ks', kousek: 'ks', kousky: 'ks',
  kousku: 'ks',
  m: 'm', metr: 'm', metry: 'm', metru: 'm', metrech: 'm', metrem: 'm', metrum: 'm', metraku: 'm',
  m2: 'm2', ctverak: 'm2', ctveraky: 'm2', ctveraku: 'm2',
  ctverecni: 'ctverecni', ctverecnich: 'ctverecni', ctverecnim: 'ctverecni', ctverecne: 'ctverecni',
  ctverecnimi: 'ctverecni', ctverecniho: 'ctverecni',
  bm: 'bm', behak: 'bm', behaky: 'bm', behaku: 'bm',
  bezny: 'bezny', bezne: 'bezny', beznych: 'bezny', beznem: 'bezny', beznim: 'bezny', bezneho: 'bezny',
  beznej: 'bezny', beznejch: 'bezny',
  kc: 'kc', korun: 'kc', koruna: 'kc', koruny: 'kc', korunu: 'kc', korunach: 'kc', korunami: 'kc',
  kacek: 'kc', kacku: 'kc',
  min: 'min', minut: 'min', minuty: 'min', minutu: 'min', minutach: 'min', minutek: 'min',
};

/**
 * Slova, která smí následovat za minutami bez jednotky („hodina dvacet práce“, „hodina dvacet,
 * fakturuj“). Jiné obsahové slovo patří k číslu jako počet další položky: „dvě hodiny tři
 * baterie“ jsou 2 h a 3 baterie, ne 2,05 h.
 */
const PO_MINUTACH = new Set([
  'prace', 'praci', 'a', 'i', 'pak', 'jeste', 'taky', 'plus', 'teda', 'tedy', 'ne', 'za', 'na', 'u', 'pro',
  'fakturuj', 'vyfakturuj', 'faktura', 'fakturu', 'celkem', 'to', 'je', 'hotovo',
]);

/** Smí za číslem na pozici `i` (konec čísla) být minuty bez jednotky? Pauza v řeči ne. */
function smiMinuty(tokeny: readonly Token[], i: number): boolean {
  const t = tokeny[i];
  if (t === undefined) return true;
  if (t.druh === 'hranice') return !t.pauza;
  return t.druh === 'slovo' && PO_MINUTACH.has(t.klic);
}

/** Jednotné číslo jednotky stojí samo za jedničku: „hodina a půl“, „metr“. */
const SAMA_JEDNICKA = new Set(['hodina', 'hodinu', 'hodinka', 'hodinku', 'metr', 'kus', 'ctverak', 'behak']);

type CteniJednotky = { jednotka: Jednotka | 'kc' | 'min'; konec: number };

function jednotka(tokeny: readonly Token[], i: number): CteniJednotky | null {
  const t = tokeny[i];
  if (t !== undefined && t.druh === 'znak' && t.klic === ',-') return { jednotka: 'kc', konec: i + 1 };
  const a = slovo(t);
  if (a === null) return null;
  const ja = SLOVA_JEDNOTEK[a];
  if (ja === undefined) return null;
  const jb = SLOVA_JEDNOTEK[slovo(tokeny[i + 1]) ?? ''];
  // „metrů čtverečních“, „čtverečních metrů“, „běžných metrů“, „metrů běžných“
  if ((ja === 'm' && jb === 'ctverecni') || (ja === 'ctverecni' && jb === 'm')) return { jednotka: 'm2', konec: i + 2 };
  if ((ja === 'm' && jb === 'bezny') || (ja === 'bezny' && jb === 'm')) return { jednotka: 'bm', konec: i + 2 };
  if (ja === 'ctverecni') return { jednotka: 'm2', konec: i + 1 };
  if (ja === 'bezny') return { jednotka: 'bm', konec: i + 1 };
  return { jednotka: ja, konec: i + 1 };
}

/** Minuty v tisícinách → tisíciny hodiny, half-up (numeric(12,3) jako množství v dokladu). */
function minutyNaTisicinyHodiny(tisicinyMinut: number): number {
  return Math.round(tisicinyMinut / 60);
}

export interface Kvantita {
  /** Tisíciny jednotky, u peněz tisíciny koruny. */
  readonly tisiciny: number;
  readonly jednotka: Jednotka | null;
  readonly cinitele: readonly number[] | null;
  /** `kc`: řečeno v korunách; `po`: „po šesti stech“; `za`: „za osm tisíc“. */
  readonly penize: 'kc' | 'po' | 'za' | null;
  /** „350 za metr“: cena za jednotku. */
  readonly zaJednotku: Jednotka | null;
  /** „čtrnáct set“, „dva tisíce“: tvar typický pro peníze. */
  readonly penezniTvar: boolean;
  /**
   * Hodiny na konci tokenů, které další slovo ještě změní: „hodina“ může dostat minuty
   * („hodina dvacet“), holé minuty na konci se před položkou rozdělí („dvě hodiny tři baterie“).
   */
  readonly otevrene: boolean;
  readonly konec: number;
}

/** Je na pozici `i` začátek čísla? */
export function zacinaCislo(tokeny: readonly Token[], i: number): boolean {
  return zaklad(tokeny, i) !== null || SAMA_JEDNICKA.has(slovo(tokeny[i]) ?? '');
}

function jeKrat(tokeny: readonly Token[], i: number): boolean {
  const t = tokeny[i];
  if (t === undefined) return false;
  if (t.druh === 'znak') return t.klic === '×';
  if (t.druh !== 'slovo') return false;
  // „pět dvacet na tři osmdesát“: „na“ jen mezi dvěma čísly
  return KRAT.has(t.klic) || (t.klic === 'na' && zaklad(tokeny, i + 1) !== null);
}

/**
 * Množství nebo částka od pozice `i`: číslo, součin, jednotka, „a půl“, minuty a „za metr“.
 * Vrací null, když na pozici `i` číslo nezačíná. `penezni`: před číslem stojí „po“ nebo „za“,
 * takže tečka a tři číslice („po 1.400“) oddělují tisíce stejně jako před „Kč“.
 */
export function kvantita(tokeny: readonly Token[], i: number, penezni = false): Kvantita | null {
  let j: number;
  let hodnota: number;
  let penezniTvar = false;
  let cinitele: number[] | null = null;
  let jedn: Jednotka | 'kc' | 'min' | null = null;

  const c = cislo(tokeny, i);
  if (c !== null) {
    hodnota = c.hodnota;
    penezniTvar = c.penezni;
    j = c.konec;
    const nasobit = c.nasobek;
    // součin „čtyři krát tři sedmdesát“
    const soucin = [hodnota];
    while (true) {
      const odkud = nasobit && soucin.length === 1 ? j : jeKrat(tokeny, j) ? j + 1 : -1;
      if (odkud < 0) break;
      const dalsi = cislo(tokeny, odkud);
      if (dalsi === null) break;
      soucin.push(dalsi.hodnota);
      penezniTvar = penezniTvar || dalsi.penezni;
      j = dalsi.konec;
    }
    if (soucin.length > 1) {
      cinitele = soucin;
      hodnota = soucin.slice(1).reduce((acc, x) => nasobTisiciny(acc, x), soucin[0] ?? 0);
    }
    const u = jednotka(tokeny, j);
    // „1.400 Kč“, „1.400 metrů“, „po 1.400“: tečka a tři číslice před jednotkou nebo měnou
    // a za „po“ nebo „za“ oddělují tisíce
    const prvni = tokeny[i];
    if ((u !== null || penezni) && cinitele === null && c.konec === i + 1 && prvni?.druh === 'cislo' && prvni.tisice !== null) {
      hodnota = prvni.tisice;
    }
    if (u !== null) {
      jedn = u.jednotka;
      j = u.konec;
    }
  } else {
    const k = slovo(tokeny[i]);
    if (k === null || !SAMA_JEDNICKA.has(k)) return null;
    const u = jednotka(tokeny, i);
    if (u === null) return null;
    hodnota = 1000;
    jedn = u.jednotka;
    j = u.konec;
  }

  // „hodina a půl“, „dvě hodiny a půl“, „hodinu a čtvrt“
  const dil = jedn !== null && cinitele === null && slovo(tokeny[j]) === 'a' ? zlomekZaA(tokeny, j + 1) : null;
  if (dil !== null) {
    hodnota += dil.tisiciny;
    j = dil.konec;
  }
  // Minuty jako díl hodiny: „dvacet minut“, „hodina dvacet minut“, „hodina dvacet“.
  // Převod na tisíciny hodiny se zaokrouhlí half-up: 20 min = 0,333 h, 40 min = 0,667 h.
  let otevrene = false;
  if (jedn === 'min') {
    hodnota = minutyNaTisicinyHodiny(hodnota);
    jedn = 'h';
  } else if (jedn === 'h' && dil === null) {
    const m = cislo(tokeny, j);
    otevrene = m === null && tokeny[j] === undefined;
    if (m !== null) {
      const u = jednotka(tokeny, m.konec);
      if (u !== null && u.jednotka === 'min') {
        hodnota += minutyNaTisicinyHodiny(m.hodnota);
        j = u.konec;
      } else if (u === null && m.jednoduche && m.hodnota >= 1000 && m.hodnota < 60_000 && smiMinuty(tokeny, m.konec) && !jeKrat(tokeny, m.konec)) {
        // „hodina dvacet“ = 1 h 20 min; s jednotkou („hodina dvacet metrů“) nebo před další
        // položkou („dvě hodiny tři baterie“) jde o další množství
        hodnota += minutyNaTisicinyHodiny(m.hodnota);
        j = m.konec;
        otevrene = tokeny[j] === undefined;
      }
    }
  }

  let penize: Kvantita['penize'] = null;
  let jednotkaVysledku: Jednotka | null = null;
  if (jedn === 'kc') penize = 'kc';
  else if (jedn !== null) jednotkaVysledku = jedn;

  // „350 za metr“, „sedm set na hodinu“
  let zaJednotku: Jednotka | null = null;
  if (jednotkaVysledku === null) {
    const k = slovo(tokeny[j]);
    const t = tokeny[j];
    if (k === 'za' || k === 'na' || (t !== undefined && t.druh === 'znak' && t.klic === '/')) {
      const u = jednotka(tokeny, j + 1);
      if (u !== null && u.jednotka !== 'kc' && u.jednotka !== 'min') {
        zaJednotku = u.jednotka;
        if (penize === null) penize = 'kc';
        j = u.konec;
      }
    }
  }

  return { tisiciny: hodnota, jednotka: jednotkaVysledku, cinitele, penize, zaJednotku, penezniTvar, otevrene, konec: j };
}
