// Stabilizátor slotů: proud částečných přepisů → posloupnost stavů bloku (ADR 0037, vize 5.3).
//
// Princip: tokeny do poslední pauzy jsou „spotřebované“ a jejich sloty jsou v základu ztuhlé
// nebo nejasné. Čerstvé tokeny za nimi se při každé události parsují znovu a skládají se
// na základ. Ztuhlý slot základu změní jen fráze za slovem opravy („teda“, „ne“) nebo
// odpověď po domluvení. Co rozpoznávač přepíše ve spotřebované části, se ignoruje.

import type {
  Blok,
  Celkem,
  Cena,
  Clovek,
  Co,
  DruhTerminu,
  Jednotka,
  JednotkaCeniku,
  Kontext,
  Mnozstvi,
  Otazka,
  Radek,
  Slot,
  SlotId,
  Veta,
  Vstup,
} from './typy.js';
import { PAUZA, holy, tokeny, type Token } from './text.js';
import { fraze, type Fraze, type Zdroje } from './fraze.js';
import { jeTerminova } from './kdy.js';
import type { Kvantita } from './cisla.js';
import { castkaHalere, naHalere } from './penize.js';
import { pripravCenik, pripravLidi } from './shoda.js';

const VYCHOZI_PAUZA_MS = 800;

interface RadekZakladu {
  readonly co: Slot<Co> | null;
  readonly kolik: Slot<Mnozstvi> | null;
  readonly cena: Slot<Cena> | null;
}

/** Sloty bez odvozených hodnot (náhled částek, odvozená věta a položka). */
interface Zaklad {
  readonly veta: Slot<Veta> | null;
  readonly kdo: Slot<Clovek> | null;
  readonly druh: Slot<DruhTerminu> | null;
  readonly den: Slot<string> | null;
  readonly cas: Slot<string> | null;
  readonly radky: readonly RadekZakladu[];
  readonly zbytek: readonly string[];
}

/**
 * Vnitřní paměť stabilizátoru. Pro volajícího neprůhledná: jen ji předá zpět do `stabilize`.
 * Je to obyčejná data (JSON), takže stav jde uložit nebo poslat.
 */
export interface Pamet {
  readonly kontext: Kontext;
  readonly zdroje: Zdroje;
  readonly text: string;
  readonly casZmeny: number;
  readonly spotrebovano: number;
  readonly pauzy: readonly number[];
  readonly zaklad: Zaklad;
  readonly domluveno: boolean;
  readonly odpovedi: boolean;
  readonly novaNahravka: boolean;
}

/** Stav krystalizace po jedné události. */
export interface Stav {
  readonly blok: Blok;
  /** Otázky po domluvení, nejvýš jedna na slot. Před domluvením prázdné. */
  readonly otazky: readonly Otazka[];
  /** Řemeslník aspoň jednou domluvil. */
  readonly domluveno: boolean;
  readonly pamet: Pamet;
}

const PRAZDNY_ZAKLAD: Zaklad = { veta: null, kdo: null, druh: null, den: null, cas: null, radky: [], zbytek: [] };

/** Počáteční stav pro jednu nahrávku nad daty firmy. */
export function zacni(kontext: Kontext): Stav {
  const pamet: Pamet = {
    kontext,
    zdroje: { lide: pripravLidi(kontext.lide), cenik: pripravCenik(kontext.cenik), dnes: kontext.dnes },
    text: '',
    casZmeny: 0,
    spotrebovano: 0,
    pauzy: [],
    zaklad: PRAZDNY_ZAKLAD,
    domluveno: false,
    odpovedi: false,
    novaNahravka: false,
  };
  return vystup(pamet);
}

/**
 * Jeden krok automatu: stav + událost z rozpoznávače → nový stav. Čistá funkce.
 *
 * Záruky:
 * - Ztuhlý slot se změní jen explicitní opravou („teda dvě hodiny“, „ne Horák, Horáková“)
 *   nebo odpovědí po domluvení; oprava změní právě jeden slot a nese `oprava.predchozi`.
 * - Slot ztuhne po pauze v řeči (`pauzaMs`) nebo po domluvení, jen když je jednoznačný.
 * - Po domluvení je ke každému nejasnému nebo chybějícímu slotu nejvýš jedna otázka.
 * - Částky a celkem jsou jen náhled v haléřích.
 */
export function stabilize(stav: Stav, vstup: Vstup): Stav {
  const p = stav.pamet;
  const pauza = p.kontext.pauzaMs ?? VYCHOZI_PAUZA_MS;
  switch (vstup.druh) {
    case 'prepis': {
      let q = p;
      if (q.novaNahravka) {
        q = { ...q, text: '', spotrebovano: 0, pauzy: [], novaNahravka: false, odpovedi: true, casZmeny: vstup.cas };
      }
      if (vstup.text === q.text) return vystup(poPauze(q, vstup.cas, pauza));
      if (q.text !== '' && vstup.cas - q.casZmeny >= pauza) q = zatuhni(q, 'pauza');
      return vystup({ ...q, text: vstup.text, casZmeny: Math.max(vstup.cas, q.casZmeny) });
    }
    case 'ticho':
      return vystup(poPauze(p, vstup.cas, pauza));
    case 'domluveno':
      return vystup({ ...zatuhni(p, 'domluveno'), domluveno: true, novaNahravka: true });
  }
}

function poPauze(q: Pamet, cas: number, pauza: number): Pamet {
  if (cas - q.casZmeny < pauza) return q;
  const pocet = tokeny(q.text).length;
  if (q.pauzy.includes(pocet) || pocet <= q.spotrebovano) return q;
  return zatuhni(q, 'pauza');
}

/** Čerstvé tokeny za spotřebovanou částí, s hranicemi za pauzy. */
function cerstve(q: Pamet): Token[] {
  const vse = tokeny(q.text);
  const vysledek: Token[] = [];
  for (let i = q.spotrebovano; i < vse.length; i++) {
    if (q.pauzy.includes(i) && i > q.spotrebovano) vysledek.push(PAUZA);
    const t = vse[i];
    if (t !== undefined) vysledek.push(t);
  }
  return vysledek;
}

function jeTerminZakladu(z: Zaklad): boolean {
  return hodnota(z.veta) === 'termin' || z.den !== null || z.cas !== null || z.druh !== null;
}

/** `mluvi`: živý náhled; `pauza`: ticho v řeči; `domluveno`: konec nahrávky. */
type Konec = 'mluvi' | 'pauza' | 'domluveno';

function sestavZ(q: Pamet, konec: Konec): { blok: Zaklad; hotovo: number } {
  const cerstva = cerstve(q);
  const terminova = jeTerminZakladu(q.zaklad) || jeTerminova(tokeny(q.text));
  const f = fraze(cerstva, q.zdroje, terminova);
  const { blok, hotovoDo } = sestav(q.zaklad, f, q.odpovedi, konec);
  const skutecnych = cerstva.slice(0, hotovoDo ?? cerstva.length).filter((t) => t !== PAUZA).length;
  return { blok, hotovo: skutecnych };
}

/** Pauza nebo domluvení: jednoznačné kandidáty ztuhnou a čerstvé tokeny se spotřebují. */
function zatuhni(q: Pamet, konec: 'pauza' | 'domluveno'): Pamet {
  const { blok, hotovo } = sestavZ(q, konec);
  const zaklad = zmraz(konec === 'domluveno' ? zhmotni(blok, q.zdroje) : blok);
  const pocet = tokeny(q.text).length;
  return {
    ...q,
    zaklad,
    spotrebovano: q.spotrebovano + hotovo,
    pauzy: q.pauzy.includes(pocet) ? q.pauzy : [...q.pauzy, pocet],
  };
}

function vystup(q: Pamet): Stav {
  const { blok: z } = sestavZ(q, 'mluvi');
  const blok = pohled(z, q.zdroje);
  return { blok, otazky: q.domluveno ? otazky(blok) : [], domluveno: q.domluveno, pamet: q };
}

// ---------- sloty ----------

function hodnota<T>(s: Slot<T> | null): T | null {
  return s !== null && s.stav !== 'nejasny' ? s.hodnota : null;
}

function kandidat<T>(h: T, text: string, oprava: Slot<T>['oprava'] = null): Slot<T> {
  return { stav: 'kandidat', hodnota: h, text, oprava };
}

function zSeznamu<T>(moznosti: readonly T[], text: string, oprava: Slot<T>['oprava'] = null): Slot<T> {
  const [prvni] = moznosti;
  return moznosti.length === 1 && prvni !== undefined
    ? kandidat(prvni, text, oprava)
    : { stav: 'nejasny', moznosti, text, oprava };
}

function ztuhniSlot<T>(s: Slot<T> | null): Slot<T> | null {
  return s !== null && s.stav === 'kandidat' ? { ...s, stav: 'ztuhly' } : s;
}

function zmraz(z: Zaklad): Zaklad {
  return {
    veta: ztuhniSlot(z.veta),
    kdo: ztuhniSlot(z.kdo),
    druh: ztuhniSlot(z.druh),
    den: ztuhniSlot(z.den),
    cas: ztuhniSlot(z.cas),
    radky: z.radky.map((r) => ({ co: ztuhniSlot(r.co), kolik: ztuhniSlot(r.kolik), cena: ztuhniSlot(r.cena) })),
    zbytek: z.zbytek,
  };
}

function stejne(a: unknown, b: unknown): boolean {
  return JSON.stringify(a) === JSON.stringify(b);
}

/** Nový slot z explicitní opravy; stejná hodnota slot nemění. */
function opravenySlot<T>(stary: Slot<T> | null, moznosti: readonly T[], text: string): Slot<T> {
  const [jedina] = moznosti;
  if (stary !== null && stary.stav !== 'nejasny' && moznosti.length === 1 && stejne(stary.hodnota, jedina)) return stary;
  return zSeznamu(moznosti, text, { predchozi: hodnota(stary) });
}

// ---------- skládání ----------

interface Prac {
  veta: Slot<Veta> | null;
  kdo: Slot<Clovek> | null;
  druh: Slot<DruhTerminu> | null;
  den: Slot<string> | null;
  cas: Slot<string> | null;
  radky: RadekZakladu[];
  zbytek: string[];
}

/** Přístup k jednomu skalárnímu slotu (kdo, věta, druh, den, čas) a hodnoty z fráze. */
interface Pristup<T> {
  readonly slot: Slot<T> | null;
  readonly nastav: (s: Slot<T>) => void;
  readonly moznosti: readonly T[];
  readonly text: string;
}

type Operace = <T>(p: Pristup<T>) => void;

/** Když je fráze skalární, zavolá `op` s přístupem k jejímu slotu a vrátí true. */
function seSkalarem(m: Prac, f: Fraze, op: Operace): boolean {
  switch (f.druh) {
    case 'clovek':
      op<Clovek>({ slot: m.kdo, nastav: (s) => (m.kdo = s), moznosti: f.moznosti, text: f.text });
      return true;
    case 'veta':
      op<Veta>({ slot: m.veta, nastav: (s) => (m.veta = s), moznosti: [f.veta], text: f.text });
      return true;
    case 'druhTerminu':
      op<DruhTerminu>({ slot: m.druh, nastav: (s) => (m.druh = s), moznosti: [f.hodnota], text: f.text });
      return true;
    case 'den':
      op<string>({ slot: m.den, nastav: (s) => (m.den = s), moznosti: [f.hodnota], text: f.text });
      return true;
    case 'cas':
      op<string>({ slot: m.cas, nastav: (s) => (m.cas = s), moznosti: [f.hodnota], text: f.text });
      return true;
    default:
      return false;
  }
}

/** Zmínka skalárního slotu bez opravy. */
function zminka(m: Prac, f: Fraze): boolean {
  return seSkalarem(m, f, (p) => {
    const stary = p.slot;
    const jedna = p.moznosti.length === 1;
    if (stary === null) {
      p.nastav(zSeznamu(p.moznosti, p.text));
    } else if (stary.stav === 'ztuhly') {
      // ztuhlý slot bez opravy nemění nic; jiná hodnota jde do zbytku
      if (!(jedna && stejne(stary.hodnota, p.moznosti[0]))) m.zbytek.push(p.text);
    } else if (stary.stav === 'kandidat') {
      if (jedna && stejne(stary.hodnota, p.moznosti[0])) return;
      // dvě různé věci bez opravy: nejasné
      const moznosti = [stary.hodnota, ...p.moznosti.filter((x) => !stejne(x, stary.hodnota))];
      p.nastav({ stav: 'nejasny', moznosti, text: `${stary.text}, ${p.text}`, oprava: stary.oprava });
    } else if (stary.stav === 'nejasny') {
      // nejasný slot zpřesní zmínka, která vybere jednu z možností
      const vybrane = stary.moznosti.filter((x) => p.moznosti.some((y) => stejne(x, y)));
      if (vybrane.length === 1) p.nastav(zSeznamu(vybrane, `${stary.text}, ${p.text}`, stary.oprava));
    }
  });
}

function jednotkySedi(a: Jednotka, b: Jednotka): boolean {
  return a === b || (a === 'm' && (b === 'm2' || b === 'bm')) || (b === 'm' && (a === 'm2' || a === 'bm'));
}

function cenikSedi(p: { readonly jednotka: JednotkaCeniku }, kolik: Mnozstvi | null): boolean {
  return kolik === null || kolik.jednotka === null || jednotkySedi(p.jednotka, kolik.jednotka);
}

type Vyklad = { slot: 'kolik'; hodnota: Mnozstvi } | { slot: 'cena'; hodnota: Cena };

/** Co číslo znamená pro daný řádek: množství, nebo cenu. Null, když k řádku nepatří. */
function vyklad(k: Kvantita, r: RadekZakladu | null): Vyklad | null {
  const co = r === null ? null : hodnota(r.co);
  const maKolik = r !== null && r.kolik !== null;
  const cena = (za: Cena['za']): Vyklad => ({ slot: 'cena', hodnota: { halere: naHalere(k.tisiciny), za } });
  if (k.penize === 'po' || k.zaJednotku !== null) return cena('jednotku');
  if (k.penize === 'za') return cena('radek');
  if (k.penize === 'kc') return cena(co?.druh === 'cenik' || maKolik ? 'jednotku' : 'radek');
  const mnozstvi: Vyklad = { slot: 'kolik', hodnota: { tisiciny: k.tisiciny, jednotka: k.jednotka, cinitele: k.cinitele } };
  if (k.jednotka !== null) {
    if (co?.druh === 'cenik' && !jednotkySedi(co.polozka.jednotka, k.jednotka)) return null;
    return mnozstvi;
  }
  // holé číslo: u volného textu je to cena, „pět set“ a „dva tisíce“ jsou cena i jinde
  if (co?.druh === 'volny' || k.penezniTvar) return cena(maKolik ? 'jednotku' : 'radek');
  return mnozstvi;
}

function slotZVykladu(v: Vyklad, text: string, stary: RadekZakladu, oprava: boolean): RadekZakladu {
  if (v.slot === 'kolik') {
    const kolik = oprava ? opravenySlot(stary.kolik, [v.hodnota], text) : kandidat(v.hodnota, text);
    // jednotka zúží nejasnou položku: „lišty dvacet běžných metrů“ jsou soklové
    const co = stary.co;
    if (!oprava && co !== null && co.stav === 'nejasny' && v.hodnota.jednotka !== null) {
      const sedi = co.moznosti.filter((c) => c.druh !== 'cenik' || cenikSedi(c.polozka, v.hodnota));
      if (sedi.length > 0 && sedi.length < co.moznosti.length) return { ...stary, kolik, co: zSeznamu(sedi, co.text, co.oprava) };
    }
    return { ...stary, kolik };
  }
  return { ...stary, cena: oprava ? opravenySlot(stary.cena, [v.hodnota], text) : kandidat(v.hodnota, text) };
}

function coZFraze(f: Fraze): readonly Co[] | null {
  if (f.druh === 'polozka') return f.moznosti.map((polozka) => ({ druh: 'cenik', polozka }));
  if (f.druh === 'volny') return [{ druh: 'volny', text: f.text }];
  return null;
}

/** Řádek bez položky, ke kterému se může přidat položka, která přijde po čísle. */
function visiciRadek(m: Prac): number {
  const i = m.radky.length - 1;
  const r = m.radky[i];
  return r !== undefined && r.co === null && (r.kolik !== null || r.cena !== null) ? i : -1;
}

function pripojCo(m: Prac, moznosti: readonly Co[], text: string): boolean {
  const i = visiciRadek(m);
  const r = m.radky[i];
  if (r === undefined) return false;
  const kolik = hodnota(r.kolik);
  const sedi = moznosti.filter((c) => (c.druh === 'cenik' ? cenikSedi(c.polozka, kolik) : kolik?.jednotka !== 'h'));
  if (sedi.length === 0) return false;
  m.radky[i] = { ...r, co: zSeznamu(sedi, text) };
  return true;
}

/** Řádek, kterého se týká položka z opravy („teda baterie patnáct set“). */
function radekPolozky(m: Prac, moznosti: readonly Co[]): number {
  for (let i = m.radky.length - 1; i >= 0; i--) {
    const r = m.radky[i];
    const co = r === undefined ? null : r.co;
    if (co === null) continue;
    const ma = co.stav === 'nejasny' ? co.moznosti : [co.hodnota];
    const sedi = ma.some((a) =>
      moznosti.some((b) =>
        a.druh === 'cenik' && b.druh === 'cenik' ? a.polozka.id === b.polozka.id : a.druh === 'volny' && b.druh === 'volny' && holy(a.text) === holy(b.text),
      ),
    );
    if (sedi) return i;
  }
  return -1;
}

/** Řádek, kterého se týká číslo z opravy („teda dvě hodiny“ → řádek v hodinách). */
function radekKvantity(m: Prac, k: Kvantita): number {
  const posledni = m.radky.length - 1;
  if (k.jednotka !== null) {
    const j = k.jednotka;
    for (const presne of [true, false]) {
      for (let i = posledni; i >= 0; i--) {
        const kolik = hodnota(m.radky[i]?.kolik ?? null);
        if (kolik === null || kolik.jednotka === null) continue;
        if (presne ? kolik.jednotka === j : jednotkySedi(kolik.jednotka, j)) return i;
      }
    }
    for (let i = posledni; i >= 0; i--) {
      const co = hodnota(m.radky[i]?.co ?? null);
      if (co !== null && co.druh === 'cenik' && jednotkySedi(co.polozka.jednotka, j)) return i;
    }
    return posledni;
  }
  if (k.penize !== null || k.zaJednotku !== null) {
    for (let i = posledni; i >= 0; i--) {
      const r = m.radky[i];
      if (r !== undefined && (r.cena !== null || hodnota(r.co)?.druh === 'volny')) return i;
    }
  }
  return posledni;
}

/** Poslední řádek, jehož množství nebo cena je právě tohle číslo. */
function radekSHodnotou(m: Prac, k: Kvantita): number {
  for (let i = m.radky.length - 1; i >= 0; i--) {
    const r = m.radky[i];
    if (r === undefined) continue;
    if (hodnota(r.kolik)?.tisiciny === k.tisiciny || hodnota(r.cena)?.halere === naHalere(k.tisiciny)) return i;
  }
  return -1;
}

function dalsiNeHranice(f: readonly Fraze[], i: number, i_pauzou: boolean): number {
  let j = i;
  while (j < f.length) {
    const x = f[j];
    if (x === undefined || x.druh !== 'hranice' || (x.pauza && !i_pauzou)) break;
    j++;
  }
  return j;
}

function druhOpravy(f: Fraze): string {
  if (f.druh === 'polozka' || f.druh === 'volny') return 'co';
  return f.druh;
}

/** Holé číslo na konci řeči ještě může dostat jednotku („teda dvě…“ → „teda dvě hodiny“). */
function cekaNaJednotku(f: readonly Fraze[], idx: number, uzavreno: boolean): boolean {
  const x = f[idx];
  return (
    !uzavreno &&
    x !== undefined &&
    x.druh === 'kvantita' &&
    x.k.jednotka === null &&
    x.k.penize === null &&
    x.k.zaJednotku === null &&
    dalsiNeHranice(f, idx + 1, true) >= f.length
  );
}

/**
 * Explicitní oprava od fráze `i` (za slovem opravy). Mění právě jeden slot.
 * Vrací index první nespotřebované fráze; když nic neopravila, vrací `i`.
 * `ceka`: oprava ještě není doříkaná a řeč pokračuje (`uzavreno` je false).
 */
function oprav(m: Prac, f: readonly Fraze[], i: number, uzavreno: boolean): number | 'ceka' {
  const a = dalsiNeHranice(f, i, true);
  const p0 = f[a];
  if (p0 === undefined) return uzavreno ? a : 'ceka';
  const b = dalsiNeHranice(f, a + 1, false);
  const p1 = f[b];
  const parem = p1 !== undefined && druhOpravy(p0) === druhOpravy(p1);
  const cil = parem && p1 !== undefined ? p1 : p0;
  const za = parem ? b + 1 : a + 1;

  // „ne Horák, Horáková“, i když „Horák“ v seznamu není
  if (p0.druh === 'volny' && p1?.druh === 'clovek') {
    m.kdo = opravenySlot(m.kdo, p1.moznosti, p1.text);
    return b + 1;
  }
  if (seSkalarem(m, cil, (p) => p.nastav(opravenySlot(p.slot, p.moznosti, p.text)))) return za;
  if (cil.druh === 'kvantita') {
    if (cekaNaJednotku(f, parem ? b : a, uzavreno)) return 'ceka';
    // „ne dvacet, dvacet čtyři“: řádek, kde je teď dvacet
    const puvodni = parem && p0.druh === 'kvantita' ? radekSHodnotou(m, p0.k) : -1;
    const ri = puvodni >= 0 ? puvodni : radekKvantity(m, cil.k);
    const r = m.radky[ri];
    const v = r === undefined ? null : vyklad(cil.k, r);
    if (r === undefined || v === null) return a;
    m.radky[ri] = slotZVykladu(v, cil.text, r, true);
    return za;
  }
  const co0 = coZFraze(p0);
  if (co0 !== null) {
    const ri = radekPolozky(m, co0);
    if (ri >= 0 && p1 !== undefined && p1.druh === 'kvantita') {
      // „teda baterie patnáct set“: mění se číslo řádku baterie
      if (cekaNaJednotku(f, b, uzavreno)) return 'ceka';
      const r = m.radky[ri];
      const v = r === undefined ? null : vyklad(p1.k, r);
      if (r !== undefined && v !== null) {
        m.radky[ri] = slotZVykladu(v, p1.text, r, true);
        return b + 1;
      }
    }
    if (ri >= 0 && parem && p1 !== undefined) {
      // „ne vinyl, laminát“
      const co1 = coZFraze(p1);
      const r = m.radky[ri];
      if (co1 !== null && r !== undefined) {
        m.radky[ri] = { ...r, co: opravenySlot(r.co, co1, p1.text) };
        return b + 1;
      }
    }
    if (ri >= 0) return a + 1;
    // „teda laminát“: mění se položka posledního řádku
    const posledni = m.radky.length - 1;
    const r = m.radky[posledni];
    if (r === undefined) return a;
    m.radky[posledni] = { ...r, co: opravenySlot(r.co, co0, p0.text) };
    return a + 1;
  }
  return a;
}

/** Po domluvení: odpověď doplní nejasný nebo chybějící slot. */
function doplnOtazku(m: Prac, f: Fraze): boolean {
  let doplneno = false;
  const skalarni = seSkalarem(m, f, (p) => {
    const stary = p.slot;
    if (stary !== null && stary.stav !== 'nejasny') return;
    const vybrane = stary === null ? p.moznosti : stary.moznosti.filter((x) => p.moznosti.some((y) => stejne(x, y)));
    p.nastav(zSeznamu(vybrane.length > 0 ? vybrane : p.moznosti, p.text, { predchozi: null }));
    doplneno = true;
  });
  if (skalarni) return doplneno;
  const co = coZFraze(f);
  if (co !== null) {
    for (let i = 0; i < m.radky.length; i++) {
      const r = m.radky[i];
      if (r === undefined) continue;
      if (r.co === null || r.co.stav === 'nejasny') {
        const nabidka = r.co === null ? co : r.co.moznosti.filter((x) => co.some((y) => stejne(x, y)));
        if (nabidka.length === 0) continue;
        m.radky[i] = { ...r, co: zSeznamu(nabidka, f.text, { predchozi: null }) };
        return true;
      }
    }
    return false;
  }
  if (f.druh === 'kvantita') {
    for (let i = 0; i < m.radky.length; i++) {
      const r = m.radky[i];
      if (r === undefined) continue;
      const v = vyklad(f.k, r);
      if (v === null) continue;
      const stary = v.slot === 'kolik' ? r.kolik : r.cena;
      const chybi = stary === null && (v.slot === 'cena' ? hodnota(r.co)?.druh === 'volny' : hodnota(r.co)?.druh === 'cenik');
      if (chybi || stary?.stav === 'nejasny') {
        m.radky[i] = slotZVykladu(v, f.text, r, true);
        return true;
      }
    }
  }
  return false;
}

/**
 * Složí čerstvé fráze na základ. `hotovoDo` je index čerstvého tokenu, od kterého zbývá
 * nedokončený konec (volný text bez čísla, „teda“ bez obsahu); null = vše hotovo.
 */
function sestav(
  zaklad: Zaklad,
  f: readonly Fraze[],
  odpovedi: boolean,
  konec: Konec,
): { blok: Zaklad; hotovoDo: number | null } {
  const m: Prac = { ...zaklad, radky: [...zaklad.radky], zbytek: [...zaklad.zbytek] };
  let cekajici: Fraze | null = null;
  let hotovoDo: number | null = null;

  const vyridCekajici = (): void => {
    if (cekajici === null) return;
    const moznosti = coZFraze(cekajici);
    if (moznosti === null || !pripojCo(m, moznosti, cekajici.text)) m.zbytek.push(cekajici.text);
    cekajici = null;
  };

  let i = 0;
  while (i < f.length) {
    const x = f[i];
    if (x === undefined) break;
    if (x.druh === 'hranice') {
      i++;
      continue;
    }
    if (x.druh === 'oprava') {
      vyridCekajici();
      const dal = oprav(m, f, i + 1, konec !== 'mluvi');
      if (dal === 'ceka') {
        // „teda“ nebo „teda dvě“ na konci: čeká na pokračování nebo pauzu
        hotovoDo = x.od;
        break;
      }
      i = dal;
      continue;
    }
    if (odpovedi) {
      vyridCekajici();
      if (doplnOtazku(m, x)) {
        i++;
        continue;
      }
      const dal = oprav(m, f, i, konec !== 'mluvi');
      if (dal === 'ceka') {
        hotovoDo = x.od;
        break;
      }
      if (dal !== i) {
        i = dal;
        continue;
      }
    }
    if (x.druh === 'clovek' || x.druh === 'veta' || x.druh === 'druhTerminu' || x.druh === 'den' || x.druh === 'cas') {
      vyridCekajici();
      zminka(m, x);
      i++;
      continue;
    }
    if (x.druh === 'kvantita') {
      if (cekajici !== null) {
        const moznosti = coZFraze(cekajici);
        if (moznosti !== null) m.radky.push({ co: zSeznamu(moznosti, cekajici.text), kolik: null, cena: null });
        cekajici = null;
      }
      const posledni = m.radky.length - 1;
      const r = m.radky[posledni];
      const v = r === undefined ? null : vyklad(x.k, r);
      if (r !== undefined && v !== null && r[v.slot] === null) {
        m.radky[posledni] = slotZVykladu(v, x.text, r, false);
      } else {
        const prazdny: RadekZakladu = { co: null, kolik: null, cena: null };
        const v0 = vyklad(x.k, null);
        if (v0 !== null) m.radky.push(slotZVykladu(v0, x.text, prazdny, false));
      }
      i++;
      continue;
    }
    if (x.druh === 'polozka') {
      vyridCekajici();
      const moznosti = coZFraze(x) ?? [];
      if (!pripojCo(m, moznosti, x.text)) m.radky.push({ co: zSeznamu(moznosti, x.text), kolik: null, cena: null });
      i++;
      continue;
    }
    if (x.druh === 'volny') {
      // volný text čeká na své číslo („baterie čtrnáct set“)
      if (cekajici !== null) m.zbytek.push(cekajici.text);
      cekajici = x;
      i++;
      continue;
    }
    i++;
  }
  if (cekajici !== null) {
    const c: Fraze = cekajici;
    if (konec === 'domluveno' || visiciRadek(m) >= 0) vyridCekajici();
    else if (hotovoDo === null) hotovoDo = c.od;
  }
  if (konec === 'domluveno') hotovoDo = null;
  return { blok: m, hotovoDo };
}

// ---------- odvozené hodnoty a náhled ----------

function odvozeneCo(r: RadekZakladu, zdroje: Zdroje): Slot<Co> | null {
  if (r.co !== null) return r.co;
  const kolik = hodnota(r.kolik);
  if (kolik === null || kolik.jednotka !== 'h') return null;
  const hodinove = zdroje.cenik.filter((p) => p.polozka.jednotka === 'h').map((p): Co => ({ druh: 'cenik', polozka: p.polozka }));
  if (hodinove.length === 0) return null;
  return zSeznamu(hodinove, '');
}

function odvozenaVeta(z: Zaklad): Slot<Veta> | null {
  if (z.veta !== null) return z.veta;
  if (z.den !== null || z.cas !== null || z.druh !== null) return kandidat<Veta>('termin', '');
  if (z.radky.length > 0) return kandidat<Veta>('polozka', '');
  return null;
}

/** Při domluvení se odvozená věta a položka stanou skutečnými sloty. */
function zhmotni(z: Zaklad, zdroje: Zdroje): Zaklad {
  return { ...z, veta: odvozenaVeta(z), radky: z.radky.map((r) => ({ ...r, co: odvozeneCo(r, zdroje) })) };
}

function castka(r: RadekZakladu, co: Slot<Co> | null): number | null {
  if (r.cena?.stav === 'nejasny' || r.kolik?.stav === 'nejasny' || co?.stav === 'nejasny') return null;
  const cena = hodnota(r.cena);
  const c = hodnota(co);
  const kolik = hodnota(r.kolik);
  if (cena !== null && cena.za === 'radek') return cena.halere;
  const jednotkova = cena !== null ? cena.halere : c !== null && c.druh === 'cenik' ? c.polozka.cenaHalere : null;
  if (jednotkova === null) return null;
  if (kolik === null) return c !== null && c.druh === 'cenik' ? null : jednotkova;
  if (c !== null && c.druh === 'cenik' && !cenikSedi(c.polozka, kolik)) return null;
  return castkaHalere(kolik.tisiciny, jednotkova);
}

function pohled(z: Zaklad, zdroje: Zdroje): Blok {
  const radky: Radek[] = z.radky.map((r) => {
    const co = odvozeneCo(r, zdroje);
    return { co, kolik: r.kolik, cena: r.cena, castkaHalere: castka(r, co) };
  });
  let celkem: Celkem | null = null;
  if (radky.length > 0) {
    const castky = radky.map((r) => r.castkaHalere);
    celkem = {
      halere: castky.reduce<number>((a, b) => a + (b ?? 0), 0),
      uplne: castky.every((c) => c !== null),
    };
  }
  return { veta: odvozenaVeta(z), kdo: z.kdo, radky, druh: z.druh, den: z.den, cas: z.cas, celkem, zbytek: z.zbytek };
}

// ---------- otázky ----------

const NAZVY_JEDNOTEK: Readonly<Record<Jednotka, string>> = { m2: 'm²', bm: 'bm', ks: 'ks', h: 'h', m: 'm' };

function cisloText(tisiciny: number): string {
  const cele = Math.trunc(tisiciny / 1000);
  const zbytek = Math.abs(tisiciny % 1000);
  const tis = String(Math.abs(cele)).replace(/\B(?=(\d{3})+(?!\d))/g, ' ');
  const des = zbytek === 0 ? '' : ',' + String(zbytek).padStart(3, '0').replace(/0+$/, '');
  return (tisiciny < 0 ? '−' : '') + tis + des;
}

function mnozstviText(m: Mnozstvi): string {
  return cisloText(m.tisiciny) + (m.jednotka === null ? '' : ' ' + NAZVY_JEDNOTEK[m.jednotka]);
}

const NAZVY_VET: Readonly<Record<Veta, string>> = { faktura: 'faktura', polozka: 'položka', termin: 'termín' };
const NAZVY_DRUHU: Readonly<Record<DruhTerminu, string>> = { zamereni: 'zaměření', prace: 'práce' };

function cenaText(c: Cena): string {
  return `${cisloText(c.halere * 10)}\u00a0Kč`;
}

function coText(c: Co): string {
  return c.druh === 'cenik' ? c.polozka.nazev : c.text;
}

function velke(s: string): string {
  return s.charAt(0).toUpperCase() + s.slice(1);
}

function nebo(moznosti: readonly string[]): string {
  if (moznosti.length <= 1) return moznosti.join('');
  return `${moznosti.slice(0, -1).join(', ')}, nebo ${moznosti[moznosti.length - 1] ?? ''}`;
}

function otazky(b: Blok): Otazka[] {
  const vysledek: Otazka[] = [];
  const nejasny = <T>(slot: SlotId, s: Slot<T> | null, uvod: string, popis: (x: T) => string): boolean => {
    if (s === null || s.stav !== 'nejasny') return false;
    vysledek.push({ slot, text: `${uvod}${velke(nebo(s.moznosti.map(popis)))}?` });
    return true;
  };
  const veta = hodnota(b.veta);
  nejasny('veta', b.veta, '', (v) => NAZVY_VET[v]);
  if (!nejasny('kdo', b.kdo, '', (c) => c.jmeno) && b.kdo === null && (veta === 'faktura' || veta === 'termin')) {
    vysledek.push({ slot: 'kdo', text: veta === 'faktura' ? 'Komu fakturovat?' : 'U koho?' });
  }
  if (veta === 'termin') {
    if (!nejasny('druh', b.druh, '', (d) => NAZVY_DRUHU[d]) && b.druh === null) {
      vysledek.push({ slot: 'druh', text: 'Zaměření, nebo práce?' });
    }
    if (!nejasny('den', b.den, '', String) && b.den === null) vysledek.push({ slot: 'den', text: 'Který den?' });
    if (!nejasny('cas', b.cas, '', String) && b.cas === null) vysledek.push({ slot: 'cas', text: 'V kolik hodin?' });
  }
  b.radky.forEach((r, i) => {
    const co = hodnota(r.co);
    const kolik = hodnota(r.kolik);
    const nazev = co !== null ? velke(coText(co)) : kolik !== null ? mnozstviText(kolik) : `Řádek ${i + 1}`;
    if (!nejasny(`radky.${i}.co`, r.co, kolik !== null ? `${mnozstviText(kolik)}: ` : '', coText) && r.co === null) {
      vysledek.push({ slot: `radky.${i}.co`, text: `${nazev}: co to je?` });
    }
    if (!nejasny(`radky.${i}.kolik`, r.kolik, `${nazev}: `, mnozstviText) && r.kolik === null && co?.druh === 'cenik' && hodnota(r.cena)?.za !== 'radek') {
      vysledek.push({ slot: `radky.${i}.kolik`, text: `${nazev}: kolik ${NAZVY_JEDNOTEK[co.polozka.jednotka]}?` });
    }
    if (!nejasny(`radky.${i}.cena`, r.cena, `${nazev}: `, cenaText) && r.cena === null && co?.druh === 'volny') {
      vysledek.push({ slot: `radky.${i}.cena`, text: `${nazev}: za kolik?` });
    }
  });
  return vysledek;
}
