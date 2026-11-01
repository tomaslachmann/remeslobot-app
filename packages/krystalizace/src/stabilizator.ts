// Stabilizátor slotů: proud částečných přepisů → posloupnost stavů bloku (ADR 0037, vize 5.3).
//
// Princip: atomy přepisu do poslední pauzy jsou „spotřebované“ a jejich sloty jsou v základu
// ztuhlé nebo nejasné. Čerstvé tokeny za nimi se při každé události parsují znovu a skládají
// se na základ. Ztuhlý slot základu změní jen fráze za slovem opravy („teda“, „ne“). Odpověď
// po domluvení jen doplní nejasný nebo chybějící slot, ostatní přidá jako nový řádek nebo do
// zbytku. Co rozpoznávač přepíše ve spotřebované části, se ignoruje; hranice spotřebované
// části se mezi přepisy zarovná (zarovnani.ts), takže číslice místo číslovek nebo doplněná
// interpunkce neposunou čerstvou část na jiné slovo.
//
// Nahrávky odděluje událost `zacatek`. Přepis po `domluveno` bez nového `zacatek` je pozdní
// finální přepis téže nahrávky (iOS i Android ho posílají až po uvolnění mikrofonu).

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
  PolozkaCeniku,
  Slot,
  SlotId,
  Veta,
  Vstup,
} from './typy.js';
import { PAUZA, holy, tokeny as tokenizuj, type Token } from './text.js';
import { fraze, jeVetaBezTerminu, type Fraze, type Zdroje } from './fraze.js';
import { jeTerminova } from './kdy.js';
import type { Kvantita } from './cisla.js';
import { castkaHalere, naHalere } from './penize.js';
import { hledani, pripravCenik, pripravLidi, type Hledani, type PripravenaPolozka, type PripravenyClovek, type Slovnik } from './shoda.js';
import { atomuPred, atomy as naAtomy, prevedPozice, type Atom } from './zarovnani.js';

const VYCHOZI_PAUZA_MS = 800;

/** Položka ceníku v paměti: jen id, celou položku dá kontext. */
type UlozeneCo = { readonly druh: 'cenik'; readonly id: string } | { readonly druh: 'volny'; readonly text: string };

interface UlozenyRadek {
  readonly co: Slot<UlozeneCo> | null;
  readonly kolik: Slot<Mnozstvi> | null;
  readonly cena: Slot<Cena> | null;
}

/** Základ, jak leží v paměti: položky ceníku jako id. */
interface UlozenyZaklad {
  readonly veta: Slot<Veta> | null;
  readonly kdo: Slot<Clovek> | null;
  readonly druh: Slot<DruhTerminu> | null;
  readonly den: Slot<string> | null;
  readonly cas: Slot<string> | null;
  readonly radky: readonly UlozenyRadek[];
  readonly zbytek: readonly string[];
}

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
  /** Data firmy. V paměti jsou jednou; řádky na položky ceníku odkazují přes id. */
  readonly kontext: Kontext;
  /** Cache fuzzy shody: slovo → skóre lidí a položek ceníku. Každé slovo se počítá jednou. */
  readonly slovnik: Slovnik;
  /** Poslední přepis nahrávky. Tokeny a atomy se z něj počítají (a drží v cache mimo paměť). */
  readonly text: string;
  readonly casZmeny: number;
  /** Kolik atomů od začátku přepisu je spotřebováno (jejich sloty jsou v základu). */
  readonly spotrebovano: number;
  /** Pauzy v řeči jako pozice v atomech. */
  readonly pauzy: readonly number[];
  /** Pauza (počet atomů), na které holé číslo na konci řeči čeká na další slovo; jinak null. */
  readonly drzeno: number | null;
  readonly zaklad: UlozenyZaklad;
  /** Řemeslník aspoň jednou domluvil. */
  readonly domluveno: boolean;
  /** Nahrávka skončila (`domluveno`); další přepis bez `zacatek` je její pozdní finální přepis. */
  readonly ukonceno: boolean;
  /** Nahrávka není první: odpovídá na otázky a doplňuje. */
  readonly odpovedi: boolean;
  /** Počet řádků na začátku nahrávky; starší řádky mění jen odpověď na otázku nebo oprava. */
  readonly radkuPred: number;
  /** Sloty, ke kterým byla na začátku nahrávky otázka. Jen ty smí odpověď doplnit. */
  readonly otazkyPred: readonly SlotId[];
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

// ---------- cache mimo paměť ----------
// Odvozená data se do paměti neukládají (byla by v JSON několikrát); počítají se z kontextu
// a textu a drží se v cache. Výsledek nezávisí na tom, jestli cache trefí.

interface Pripravene {
  readonly lide: readonly PripravenyClovek[];
  readonly cenik: readonly PripravenaPolozka[];
  readonly podleId: ReadonlyMap<string, PolozkaCeniku>;
}

const PRIPRAVENE = new WeakMap<Kontext, Pripravene>();

function priprav(k: Kontext): Pripravene {
  let p = PRIPRAVENE.get(k);
  if (p === undefined) {
    p = { lide: pripravLidi(k.lide), cenik: pripravCenik(k.cenik), podleId: new Map(k.cenik.map((x) => [x.id, x])) };
    PRIPRAVENE.set(k, p);
  }
  return p;
}

interface Rozlozeni {
  readonly text: string;
  readonly tokeny: readonly Token[];
  readonly atomy: readonly Atom[];
}

/** Posledních pár přepisů (starý a nový text jedné události). */
let ROZLOZENE: readonly Rozlozeni[] = [];

function rozloz(text: string): Rozlozeni {
  const hotove = ROZLOZENE.find((r) => r.text === text);
  if (hotove !== undefined) return hotove;
  const tokeny = tokenizuj(text);
  const r: Rozlozeni = { text, tokeny, atomy: naAtomy(tokeny) };
  ROZLOZENE = [r, ...ROZLOZENE.slice(0, 3)];
  return r;
}

function mapSlot<A, B>(s: Slot<A> | null, f: (a: A) => B): Slot<B> | null {
  if (s === null) return null;
  const oprava = s.oprava === null ? null : { predchozi: s.oprava.predchozi === null ? null : f(s.oprava.predchozi) };
  return s.stav === 'nejasny'
    ? { stav: 'nejasny', moznosti: s.moznosti.map(f), text: s.text, oprava }
    : { stav: s.stav, hodnota: f(s.hodnota), text: s.text, oprava };
}

const NACTENE = new WeakMap<UlozenyZaklad, Zaklad>();

function uloz(z: Zaklad): UlozenyZaklad {
  const naId = (c: Co): UlozeneCo => (c.druh === 'cenik' ? { druh: 'cenik', id: c.polozka.id } : c);
  const u: UlozenyZaklad = { ...z, radky: z.radky.map((r) => ({ ...r, co: mapSlot(r.co, naId) })) };
  NACTENE.set(u, z);
  return u;
}

function nacti(u: UlozenyZaklad, pr: Pripravene): Zaklad {
  let z = NACTENE.get(u);
  if (z === undefined) {
    const zId = (c: UlozeneCo): Co => {
      if (c.druh === 'volny') return c;
      const polozka = pr.podleId.get(c.id);
      if (polozka === undefined) throw new Error(`krystalizace: položka ceníku ${c.id} v kontextu chybí`);
      return { druh: 'cenik', polozka };
    };
    z = { ...u, radky: u.radky.map((r) => ({ ...r, co: mapSlot(r.co, zId) })) };
    NACTENE.set(u, z);
  }
  return z;
}

/** Co potřebuje jedna událost: připravená data firmy, hledání se slovníkem, práh pauzy. */
interface Prostredi {
  readonly pr: Pripravene;
  readonly h: Hledani;
  readonly pauza: number;
  readonly dnes: string;
}

/** Počáteční stav pro jeden blok nad daty firmy. */
export function zacni(kontext: Kontext): Stav {
  const pamet: Pamet = {
    kontext,
    slovnik: {},
    text: '',
    casZmeny: 0,
    spotrebovano: 0,
    pauzy: [],
    drzeno: null,
    zaklad: uloz(PRAZDNY_ZAKLAD),
    domluveno: false,
    ukonceno: false,
    odpovedi: false,
    radkuPred: 0,
    otazkyPred: [],
  };
  return vystup(pamet, prostredi(pamet));
}

function prostredi(p: Pamet): Prostredi {
  const pr = priprav(p.kontext);
  return { pr, h: hledani(pr.lide, pr.cenik, p.slovnik), pauza: p.kontext.pauzaMs ?? VYCHOZI_PAUZA_MS, dnes: p.kontext.dnes };
}

/**
 * Jeden krok automatu: stav + událost z rozpoznávače → nový stav. Čistá funkce.
 *
 * Záruky:
 * - Ztuhlý slot se změní jen explicitní opravou („teda dvě hodiny“, „ne Horák, Horáková“);
 *   oprava změní právě jeden slot a nese `oprava.predchozi`.
 * - Další nahrávka (po `zacatek`) mění řádky z dřívějších nahrávek jen opravou, nebo když
 *   odpovídá na otázku k tomu slotu. Jinak přidá nový řádek nebo jde do zbytku.
 * - Slot ztuhne po pauze v řeči (`pauzaMs`) nebo po domluvení, jen když je jednoznačný. Holé
 *   číslo na konci řeči na pauze neztuhne, počká na další slovo („čtrnáct | set“).
 * - Po domluvení je ke každému nejasnému nebo chybějícímu slotu nejvýš jedna otázka.
 * - Částky a celkem jsou jen náhled v haléřích bez DPH; závazně je počítá server.
 */
export function stabilize(stav: Stav, vstup: Vstup): Stav {
  const p = stav.pamet;
  const c = prostredi(p);
  switch (vstup.druh) {
    case 'zacatek':
      return vystup(zacatek(p, vstup.cas, c), c);
    case 'prepis': {
      if (p.ukonceno) return vystup(pozdniPrepis(p, vstup.text, vstup.cas, c), c);
      if (vstup.text === p.text) return vystup(poPauze(p, vstup.cas, c), c);
      const q = p.text === '' ? p : poPauze(p, vstup.cas, c);
      return vystup(prepis(q, vstup.text, vstup.cas), c);
    }
    case 'ticho':
      return vystup(p.ukonceno ? p : poPauze(p, vstup.cas, c), c);
    case 'domluveno':
      return vystup({ ...zatuhni(p, 'domluveno', c), domluveno: true, ukonceno: true }, c);
  }
}

/** Nový text nahrávky: hranice spotřebované části a pauzy se převedou zarovnáním. */
function prepis(q: Pamet, text: string, cas: number): Pamet {
  const [spotrebovano = 0, ...pauzy] = prevedPozice(rozloz(q.text).atomy, rozloz(text).atomy, [q.spotrebovano, ...q.pauzy]);
  return { ...q, text, spotrebovano, pauzy: [...new Set(pauzy)], drzeno: null, casZmeny: Math.max(cas, q.casZmeny) };
}

/**
 * Přepis po domluvení bez nového `zacatek`: finální výsledek téže nahrávky. Revize spotřebované
 * části se ignoruje jako vždy; nová slova na konci se zpracují, jako by zaznělo domluveno.
 * Stejný text (třeba jen s tečkou) nic nezmění.
 */
function pozdniPrepis(p: Pamet, text: string, cas: number, c: Prostredi): Pamet {
  if (text === p.text) return p;
  const q = prepis(p, text, cas);
  return q.spotrebovano < rozloz(text).atomy.length ? zatuhni(q, 'domluveno', c) : q;
}

/**
 * Řemeslník znovu stiskl mikrofon: začíná nová nahrávka. Když předchozí nedostala `domluveno`,
 * ukončí se teď. Zapamatuje se, kolik řádků blok má a ke kterým slotům jsou otázky.
 */
function zacatek(p: Pamet, cas: number, c: Prostredi): Pamet {
  let q = p;
  if (!q.ukonceno) {
    if (q.text === '') return q;
    q = { ...zatuhni(q, 'domluveno', c), domluveno: true };
  }
  const z = nacti(q.zaklad, c.pr);
  return {
    ...q,
    text: '',
    spotrebovano: 0,
    pauzy: [],
    drzeno: null,
    casZmeny: cas,
    ukonceno: false,
    odpovedi: true,
    radkuPred: z.radky.length,
    otazkyPred: otazky(pohled(z, c.pr.cenik)).map((o) => o.slot),
  };
}

function poPauze(q: Pamet, cas: number, c: Prostredi): Pamet {
  if (cas - q.casZmeny < c.pauza) return q;
  const pocet = rozloz(q.text).atomy.length;
  if (q.pauzy.includes(pocet) || pocet <= q.spotrebovano || q.drzeno === pocet) return q;
  return zatuhni(q, 'pauza', c);
}

/** Čerstvé tokeny za spotřebovanou částí, s hranicemi za pauzy, a index tokenu, kde začínají. */
function cerstve(q: Pamet): { tokeny: Token[]; od: number } {
  const { tokeny, atomy } = rozloz(q.text);
  const od = q.spotrebovano === 0 ? 0 : (atomy[q.spotrebovano - 1]?.do ?? tokeny.length);
  const pauzy = new Set<number>();
  for (const p of q.pauzy) {
    const a = atomy[p - 1];
    if (p > q.spotrebovano && a !== undefined) pauzy.add(a.do);
  }
  const vysledek: Token[] = [];
  for (let i = od; i < tokeny.length; i++) {
    if (pauzy.has(i) && i > od) vysledek.push(PAUZA);
    const t = tokeny[i];
    if (t !== undefined) vysledek.push(t);
  }
  return { tokeny: vysledek, od };
}

/** Je věta o termínu? Faktura nebo položka termínem nejsou, ani s „dneska“ nebo „v pondělí“. */
function jeTermin(z: Zaklad, tokeny: readonly Token[]): boolean {
  const veta = hodnota(z.veta);
  if (veta === 'faktura' || veta === 'polozka') return false;
  if (veta === 'termin' || z.den !== null || z.cas !== null || z.druh !== null) return true;
  return !jeVetaBezTerminu(tokeny) && jeTerminova(tokeny);
}

/** `mluvi`: živý náhled; `pauza`: ticho v řeči; `domluveno`: konec nahrávky. */
type Konec = 'mluvi' | 'pauza' | 'domluveno';

/**
 * Složí čerstvé tokeny na základ. `hotovo` je index tokenu, kam až je čerstvá část vyřízená;
 * `drzi`: holé číslo na konci čeká přes pauzu na další slovo.
 */
function sestavZ(q: Pamet, konec: Konec, c: Prostredi): { blok: Zaklad; hotovo: number; drzi: boolean } {
  const { tokeny: cerstva, od } = cerstve(q);
  const zaklad = nacti(q.zaklad, c.pr);
  const zdroje: Zdroje = { hledani: c.h, dnes: c.dnes };
  const f = fraze(cerstva, zdroje, jeTermin(zaklad, rozloz(q.text).tokeny));
  const odpoved = q.odpovedi ? { radkuPred: q.radkuPred, otazky: new Set(q.otazkyPred) } : null;
  const { blok, hotovoDo, drzi } = sestav(zaklad, f, odpoved, konec);
  const skutecnych = cerstva.slice(0, hotovoDo ?? cerstva.length).filter((t) => !(t.druh === 'hranice' && t.pauza)).length;
  return { blok, hotovo: od + skutecnych, drzi };
}

/**
 * Pauza nebo domluvení: jednoznačné kandidáty ztuhnou a čerstvé atomy se spotřebují. Když na
 * konci čeká holé číslo, pauza se nezapíše, aby se číslo spojilo s dalším slovem („čtrnáct set“).
 */
function zatuhni(q: Pamet, konec: 'pauza' | 'domluveno', c: Prostredi): Pamet {
  const { blok, hotovo, drzi } = sestavZ(q, konec, c);
  const zaklad = uloz(zmraz(konec === 'domluveno' ? zhmotni(blok, c.pr.cenik) : blok));
  const { atomy } = rozloz(q.text);
  const pocet = atomy.length;
  return {
    ...q,
    zaklad,
    spotrebovano: Math.max(q.spotrebovano, atomuPred(atomy, hotovo)),
    pauzy: drzi || q.pauzy.includes(pocet) ? q.pauzy : [...q.pauzy, pocet],
    drzeno: drzi ? pocet : null,
  };
}

function vystup(q: Pamet, c: Prostredi): Stav {
  const { blok: z } = sestavZ(q, 'mluvi', c);
  const blok = pohled(z, c.pr.cenik);
  return { blok, otazky: q.domluveno ? otazky(blok) : [], domluveno: q.domluveno, pamet: { ...q, slovnik: c.h.slovnik() } };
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

/**
 * Nový slot z explicitní opravy; stejná hodnota slot nemění. Druhá oprava téhož slotu ještě
 * před ztuhnutím („ne doprava, teda vinyl“) nese pořád hodnotu před první opravou.
 */
function opravenySlot<T>(stary: Slot<T> | null, moznosti: readonly T[], text: string): Slot<T> {
  const [jedina] = moznosti;
  if (stary !== null && stary.stav !== 'nejasny' && moznosti.length === 1 && stejne(stary.hodnota, jedina)) return stary;
  const predchozi = stary !== null && stary.stav !== 'ztuhly' && stary.oprava !== null ? stary.oprava.predchozi : hodnota(stary);
  return zSeznamu(moznosti, text, { predchozi });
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
  readonly id: SlotId;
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
      op<Clovek>({ id: 'kdo', slot: m.kdo, nastav: (s) => (m.kdo = s), moznosti: f.moznosti, text: f.text });
      return true;
    case 'veta':
      op<Veta>({ id: 'veta', slot: m.veta, nastav: (s) => (m.veta = s), moznosti: [f.veta], text: f.text });
      return true;
    case 'druhTerminu':
      op<DruhTerminu>({ id: 'druh', slot: m.druh, nastav: (s) => (m.druh = s), moznosti: [f.hodnota], text: f.text });
      return true;
    case 'den':
      op<string>({ id: 'den', slot: m.den, nastav: (s) => (m.den = s), moznosti: [f.hodnota], text: f.text });
      return true;
    case 'cas':
      op<string>({ id: 'cas', slot: m.cas, nastav: (s) => (m.cas = s), moznosti: [f.hodnota], text: f.text });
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

/** `nejasne`: cena může být za jednotku i za řádek (možnosti nejasného slotu). */
type Vyklad = { slot: 'kolik'; hodnota: Mnozstvi } | { slot: 'cena'; hodnota: Cena; nejasne: readonly Cena[] | null };

/**
 * Cena za celý řádek u ceníkové položky s množstvím nad 1: když je blíž jednotkové ceně
 * z ceníku než ceně celého řádku, nevíme, jestli řemeslník neříkal cenu za jednotku
 * („dvacet metrů vinylu za sto padesát“). Hranice je geometrický střed obou: jednotková
 * cena × √množství (20 m² vinylu po 350 Kč: pod 1 565 Kč je to nejasné). Vrací možnosti.
 */
function nejasnaCena(c: Cena, co: Co | null, kolik: Mnozstvi | null): readonly Cena[] | null {
  if (c.za !== 'radek' || co === null || co.druh !== 'cenik' || kolik === null || kolik.tisiciny <= 1000) return null;
  if (!cenikSedi(co.polozka, kolik)) return null;
  const jednotkova = co.polozka.cenaHalere;
  if (jednotkova <= 0 || c.halere / jednotkova >= Math.sqrt(kolik.tisiciny / 1000)) return null;
  return [{ halere: c.halere, za: 'jednotku' }, c];
}

/**
 * Co číslo znamená pro daný řádek: množství, nebo cenu. Null, když k řádku nepatří.
 *
 * Pravidla ceny (stejná pro „500 Kč“ i „pět set“):
 * - „po X“ a „X za metr“ jsou cena za jednotku, „za X“ je cena za celý řádek („vinyl dvacet
 *   metrů za sedm tisíc“). U ceníkové položky s množstvím nad 1, kde je X blízko jednotkové
 *   ceny, je cena nejasná: za jednotku, nebo za řádek (`nejasnaCena`).
 * - Částka bez „po“ a „za“ je cena za jednotku, když řádek už má množství; jinak cena řádku
 *   („doprava 500 Kč“ i „doprava pět set“ je 500 Kč za dopravu).
 * - Součin rozměrů („pět dvacet krát čtyři“) cenou není nikdy; u volného textu je to plocha v m².
 */
function vyklad(k: Kvantita, r: RadekZakladu | null): Vyklad | null {
  const co = r === null ? null : hodnota(r.co);
  const maKolik = r !== null && r.kolik !== null;
  const cena = (za: Cena['za']): Vyklad => ({ slot: 'cena', hodnota: { halere: naHalere(k.tisiciny), za }, nejasne: null });
  if (k.cinitele !== null) {
    if (k.jednotka !== null && co?.druh === 'cenik' && !jednotkySedi(co.polozka.jednotka, k.jednotka)) return null;
    const jednotka = k.jednotka ?? (co?.druh === 'volny' ? 'm2' : null);
    return { slot: 'kolik', hodnota: { tisiciny: k.tisiciny, jednotka, cinitele: k.cinitele } };
  }
  if (k.penize === 'po' || k.zaJednotku !== null) return cena('jednotku');
  if (k.penize === 'za') {
    const c: Cena = { halere: naHalere(k.tisiciny), za: 'radek' };
    return { slot: 'cena', hodnota: c, nejasne: r === null ? null : nejasnaCena(c, co, hodnota(r.kolik)) };
  }
  if (k.penize === 'kc') return cena(maKolik ? 'jednotku' : 'radek');
  const mnozstvi: Vyklad = { slot: 'kolik', hodnota: { tisiciny: k.tisiciny, jednotka: k.jednotka, cinitele: k.cinitele } };
  if (k.jednotka !== null) {
    if (co?.druh === 'cenik' && !jednotkySedi(co.polozka.jednotka, k.jednotka)) return null;
    return mnozstvi;
  }
  // holé číslo: u volného textu je to cena, „pět set“ a „dva tisíce“ jsou cena i jinde
  if (co?.druh === 'volny' || k.penezniTvar) return cena(maKolik ? 'jednotku' : 'radek');
  return mnozstvi;
}

/** Oprava holým číslem („teda tři“) převezme jednotku z původního množství řádku. */
function sJednotkouRadku(v: Vyklad | null, r: RadekZakladu): Vyklad | null {
  if (v === null || v.slot !== 'kolik' || v.hodnota.jednotka !== null) return v;
  const puvodni = hodnota(r.kolik);
  if (puvodni === null || puvodni.jednotka === null) return v;
  return { slot: 'kolik', hodnota: { ...v.hodnota, jednotka: puvodni.jednotka } };
}

function slotZVykladu(v: Vyklad, text: string, stary: RadekZakladu, oprava: boolean): RadekZakladu {
  if (v.slot === 'kolik') {
    const kolik = oprava ? opravenySlot(stary.kolik, [v.hodnota], text) : kandidat(v.hodnota, text);
    // jednotka zúží nejasnou položku: „lišty dvacet běžných metrů“ jsou soklové
    let co = stary.co;
    if (!oprava && co !== null && co.stav === 'nejasny' && v.hodnota.jednotka !== null) {
      const sedi = co.moznosti.filter((c) => c.druh !== 'cenik' || cenikSedi(c.polozka, v.hodnota));
      if (sedi.length > 0 && sedi.length < co.moznosti.length) co = zSeznamu(sedi, co.text, co.oprava);
    }
    // „vinyl za sto padesát dvacet metrů“: množství přišlo po ceně; ztuhlou cenu nemění
    let cena = stary.cena;
    if (!oprava && cena !== null && cena.stav === 'kandidat') {
      const nejasne = nejasnaCena(cena.hodnota, hodnota(co), v.hodnota);
      if (nejasne !== null) cena = zSeznamu(nejasne, cena.text, cena.oprava);
    }
    return { ...stary, co, kolik, cena };
  }
  const moznosti = v.nejasne ?? [v.hodnota];
  return { ...stary, cena: oprava ? opravenySlot(stary.cena, moznosti, text) : zSeznamu(moznosti, text) };
}

function coZFraze(f: Fraze): readonly Co[] | null {
  if (f.druh === 'polozka') return f.moznosti.map((polozka) => ({ druh: 'cenik', polozka }));
  if (f.druh === 'volny') return [{ druh: 'volny', text: f.text }];
  return null;
}

/**
 * Řádek bez položky, ke kterému se může přidat položka, která přijde po čísle. Jen od řádku
 * `od`: další nahrávka nepřidá položku k řádku z dřívější nahrávky (to dělá odpověď na otázku).
 */
function visiciRadek(m: Prac, od: number): number {
  const i = m.radky.length - 1;
  const r = m.radky[i];
  return i >= od && r !== undefined && r.co === null && (r.kolik !== null || r.cena !== null) ? i : -1;
}

function pripojCo(m: Prac, moznosti: readonly Co[], text: string, od: number): boolean {
  const i = visiciRadek(m, od);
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

/** Množství s jednotkou, cena, nebo holé číslo (může být obojí). */
function druhCisla(k: Kvantita): 'mnozstvi' | 'cena' | 'hole' {
  if (k.cinitele !== null || k.jednotka !== null) return 'mnozstvi';
  if (k.penize !== null || k.zaJednotku !== null || k.penezniTvar) return 'cena';
  return 'hole';
}

/**
 * Jsou dvě fráze za opravou dvojice „ne X, Y“? U čísel jen se stejnou jednotkou nebo když je
 * jedno z nich holé („ne dvacet, dvacet čtyři metrů“); „teda dvě hodiny tři kusy“ dvojice není.
 */
function jeDvojice(a: Fraze, b: Fraze): boolean {
  if (druhOpravy(a) !== druhOpravy(b)) return false;
  if (a.druh !== 'kvantita' || b.druh !== 'kvantita') return true;
  const da = druhCisla(a.k);
  const db = druhCisla(b.k);
  if (da === 'hole' || db === 'hole') return true;
  if (da !== db) return false;
  return a.k.jednotka === null || b.k.jednotka === null || jednotkySedi(a.k.jednotka, b.k.jednotka);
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

/** Položky slotu `co` (hodnota, nebo možnosti nejasného slotu). */
function polozkySlotu(s: Slot<Co> | null): readonly Co[] {
  if (s === null) return [];
  return s.stav === 'nejasny' ? s.moznosti : [s.hodnota];
}

/**
 * Oprava položky řádku `ri`. Volný text nikdy nepřepíše položku z ceníku (ani odvozenou práci
 * u hodin); takovou opravu dostane model na serveru ve zbytku.
 */
function opravCo(m: Prac, ri: number, co: readonly Co[], text: string): void {
  const r = m.radky[ri];
  const volny = co.every((c) => c.druh === 'volny');
  const cenikovy = r !== undefined && (polozkySlotu(r.co).some((c) => c.druh === 'cenik') || hodnota(r.kolik)?.jednotka === 'h');
  if (r === undefined || (volny && cenikovy)) {
    m.zbytek.push(text);
    return;
  }
  m.radky[ri] = { ...r, co: opravenySlot(r.co, co, text) };
}

/**
 * Explicitní oprava od fráze `i` (za slovem opravy). Mění právě jeden slot.
 * Vrací index první nespotřebované fráze; když nic neopravila, vrací `i`.
 * `ceka`: oprava ještě není doříkaná. Samotné „teda“ čeká i přes pauzu („teda | dvě hodiny“),
 * vzdá se až po domluvení; holé číslo („teda dvě…“) čeká na jednotku jen do pauzy.
 */
function oprav(m: Prac, f: readonly Fraze[], i: number, konec: Konec): number | 'ceka' {
  const uzavreno = konec !== 'mluvi';
  const a = dalsiNeHranice(f, i, true);
  const p0 = f[a];
  if (p0 === undefined) return konec === 'domluveno' ? a : 'ceka';
  if (p0.druh === 'oprava') return a;
  const b = dalsiNeHranice(f, a + 1, false);
  const p1 = f[b];
  const parem = p1 !== undefined && jeDvojice(p0, p1);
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
    const v = r === undefined ? null : sJednotkouRadku(vyklad(cil.k, r), r);
    if (r === undefined || v === null) return a;
    m.radky[ri] = slotZVykladu(v, cil.text, r, true);
    return za;
  }
  const co0 = coZFraze(p0);
  if (co0 === null) return a;
  if (parem && p1 !== undefined) {
    // „ne vinyl, laminát“, „ne dlažba, vinyl“: platí Y, na řádku X, jinak na posledním
    const nalezeny = radekPolozky(m, co0);
    opravCo(m, nalezeny >= 0 ? nalezeny : m.radky.length - 1, coZFraze(p1) ?? [], p1.text);
    return b + 1;
  }
  const ri = radekPolozky(m, co0);
  if (ri >= 0 && p1 !== undefined && p1.druh === 'kvantita') {
    // „teda baterie patnáct set“: mění se číslo řádku baterie
    if (cekaNaJednotku(f, b, uzavreno)) return 'ceka';
    const r = m.radky[ri];
    const v = r === undefined ? null : sJednotkouRadku(vyklad(p1.k, r), r);
    if (r !== undefined && v !== null) {
      m.radky[ri] = slotZVykladu(v, p1.text, r, true);
      return b + 1;
    }
  }
  if (ri >= 0) return a + 1;
  // „teda laminát“: mění se položka posledního řádku
  opravCo(m, m.radky.length - 1, co0, p0.text);
  return a + 1;
}

/**
 * Další nahrávka: fráze doplní slot, ke kterému byla na začátku nahrávky otázka (nejasný nebo
 * chybějící). Hledá se od nejnovějšího řádku. Jiné sloty odpověď nedoplní.
 */
function doplnOtazku(m: Prac, f: Fraze, otazky: ReadonlySet<SlotId>): boolean {
  let doplneno = false;
  const skalarni = seSkalarem(m, f, (p) => {
    const stary = p.slot;
    if (!otazky.has(p.id) || (stary !== null && stary.stav !== 'nejasny')) return;
    const vybrane = stary === null ? p.moznosti : stary.moznosti.filter((x) => p.moznosti.some((y) => stejne(x, y)));
    p.nastav(zSeznamu(vybrane.length > 0 ? vybrane : p.moznosti, p.text, { predchozi: null }));
    doplneno = true;
  });
  if (skalarni) return doplneno;
  const co = coZFraze(f);
  if (co !== null) {
    for (let i = m.radky.length - 1; i >= 0; i--) {
      const r = m.radky[i];
      if (r === undefined || !otazky.has(`radky.${i}.co`) || (r.co !== null && r.co.stav !== 'nejasny')) continue;
      const kolik = hodnota(r.kolik);
      const nabidka = (r.co === null ? co : r.co.moznosti.filter((x) => co.some((y) => stejne(x, y)))).filter(
        (c) => c.druh !== 'cenik' || cenikSedi(c.polozka, kolik),
      );
      if (nabidka.length === 0) continue;
      m.radky[i] = { ...r, co: zSeznamu(nabidka, f.text, { predchozi: null }) };
      return true;
    }
    return false;
  }
  if (f.druh === 'kvantita') {
    for (let i = m.radky.length - 1; i >= 0; i--) {
      const r = m.radky[i];
      if (r === undefined) continue;
      const v0 = vyklad(f.k, r);
      if (v0 === null) continue;
      // odpověď na „za m², nebo celkem?“ říká „za X“ schválně: cena řádku
      const v: Vyklad = v0.slot === 'cena' ? { ...v0, nejasne: null } : v0;
      const stary = v.slot === 'kolik' ? r.kolik : r.cena;
      if (!otazky.has(`radky.${i}.${v.slot}`) || (stary !== null && stary.stav !== 'nejasny')) continue;
      m.radky[i] = slotZVykladu(v, f.text, r, true);
      return true;
    }
  }
  return false;
}

/** Začátek další nahrávky: kolik řádků blok měl a ke kterým slotům byly otázky. */
interface Odpoved {
  readonly radkuPred: number;
  readonly otazky: ReadonlySet<SlotId>;
}

/**
 * Číslo na konci řeči, které další slovo ještě změní: holé číslo („čtrnáct“ → „čtrnáct set“,
 * „dvacet“ → „dvacet dva“) a hodiny, které můžou dostat nebo ztratit minuty („hodina“ →
 * „hodina dvacet“, „dvě hodiny tři“ → „dvě hodiny“ a „tři baterie“).
 */
function muzeRust(k: Kvantita): boolean {
  if (k.otevrene) return true;
  return k.jednotka === null && k.cinitele === null && k.zaJednotku === null && !k.penezniTvar && k.penize !== 'kc';
}

/**
 * Složí čerstvé fráze na základ. `hotovoDo` je index čerstvého tokenu, od kterého zbývá
 * nedokončený konec (volný text bez čísla, „teda“ bez obsahu); null = vše hotovo.
 */
function sestav(
  zaklad: Zaklad,
  vse: readonly Fraze[],
  odpoved: Odpoved | null,
  konec: Konec,
): { blok: Zaklad; hotovoDo: number | null; drzi: boolean } {
  const m: Prac = { ...zaklad, radky: [...zaklad.radky], zbytek: [...zaklad.zbytek] };
  // řádky z dřívějších nahrávek: bez opravy je mění jen odpověď na otázku
  const odRadku = odpoved?.radkuPred ?? 0;
  let cekajici: Fraze | null = null;
  let hotovoDo: number | null = null;

  // Číslo, které ještě může růst, na pauze neztuhne: „čtrnáct | set“ je 1 400, „dvacet | dva“
  // je 22, „hodina | dvacet“ je 1 h 20 min.
  // Oprava má vlastní čekání (`oprav`), proto se drží jen mimo ni.
  let f = vse;
  let drziOd: number | null = null;
  if (konec === 'pauza' && !f.some((x) => x.druh === 'oprava')) {
    let posledni = f.length - 1;
    while (posledni >= 0 && f[posledni]?.druh === 'hranice') posledni--;
    const x = f[posledni];
    if (x !== undefined && x.druh === 'kvantita' && muzeRust(x.k)) {
      f = f.slice(0, posledni);
      drziOd = x.od;
    }
  }

  const novyRadekS = (co: Fraze): void => {
    const moznosti = coZFraze(co);
    if (moznosti !== null) m.radky.push({ co: zSeznamu(moznosti, co.text), kolik: null, cena: null });
  };
  const vyridCekajici = (): void => {
    if (cekajici === null) return;
    const moznosti = coZFraze(cekajici);
    if (moznosti === null || !pripojCo(m, moznosti, cekajici.text, odRadku)) m.zbytek.push(cekajici.text);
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
    if (x.druh === 'zbytek') {
      vyridCekajici();
      m.zbytek.push(x.text);
      i++;
      continue;
    }
    if (x.druh === 'oprava') {
      vyridCekajici();
      const dal = oprav(m, f, i + 1, konec);
      if (dal === 'ceka') {
        // „teda“ nebo „teda dvě“ na konci: čeká na pokračování (holé číslo jen do pauzy)
        hotovoDo = x.od;
        break;
      }
      i = dal;
      continue;
    }
    if (x.druh === 'kvantita' && x.kPolozce) {
      // „pět set za dopravu“: nový řádek s cenou, položka za ním se k němu připojí
      if (cekajici !== null) novyRadekS(cekajici);
      cekajici = null;
      const v0 = vyklad(x.k, null);
      if (v0 !== null) m.radky.push(slotZVykladu(v0, x.text, { co: null, kolik: null, cena: null }, false));
      i++;
      continue;
    }
    // Další nahrávka: fráze nejdřív zkusí odpovědět na otázku. Ztuhlý slot ani prázdný slot
    // dřívějšího řádku bez otázky nemění: co nic nedoplní, jde jako nový řádek nebo do zbytku.
    // Číslo hned za novou položkou nebo volným textem patří jim („lišty | osmnáct metrů“).
    const kNovemu = x.druh === 'kvantita' && (cekajici !== null || m.radky.length > odRadku);
    if (odpoved !== null && !kNovemu) {
      vyridCekajici();
      if (doplnOtazku(m, x, odpoved.otazky)) {
        i++;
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
      if (cekajici !== null) novyRadekS(cekajici);
      cekajici = null;
      const posledni = m.radky.length - 1;
      const r = m.radky[posledni];
      const v = r === undefined || posledni < odRadku ? null : vyklad(x.k, r);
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
      if (!pripojCo(m, moznosti, x.text, odRadku)) m.radky.push({ co: zSeznamu(moznosti, x.text), kolik: null, cena: null });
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
    if (konec === 'domluveno' || visiciRadek(m, odRadku) >= 0) vyridCekajici();
    else if (hotovoDo === null) hotovoDo = c.od;
  }
  if (drziOd !== null) hotovoDo = Math.min(hotovoDo ?? drziOd, drziOd);
  if (konec === 'domluveno') hotovoDo = null;
  return { blok: m, hotovoDo, drzi: drziOd !== null };
}

// ---------- odvozené hodnoty a náhled ----------

function odvozeneCo(r: RadekZakladu, cenik: readonly PripravenaPolozka[]): Slot<Co> | null {
  if (r.co !== null) return r.co;
  const kolik = hodnota(r.kolik);
  if (kolik === null || kolik.jednotka !== 'h') return null;
  const hodinove = cenik.filter((p) => p.polozka.jednotka === 'h').map((p): Co => ({ druh: 'cenik', polozka: p.polozka }));
  if (hodinove.length === 0) return null;
  return zSeznamu(hodinove, '');
}

function odvozenaVeta(z: Zaklad): Slot<Veta> | null {
  if (z.veta !== null) return z.veta;
  if (z.den !== null || z.cas !== null || z.druh !== null) return kandidat<Veta>('termin', '');
  if (z.radky.length > 0) return kandidat<Veta>('polozka', '');
  return null;
}

/**
 * Při domluvení se odvozená položka (práce u hodin) stane skutečným slotem. Odvozená věta ne:
 * je jen odhad z řádků, takže ji další nahrávka („vyfakturuj“) ještě určí.
 */
function zhmotni(z: Zaklad, cenik: readonly PripravenaPolozka[]): Zaklad {
  return { ...z, radky: z.radky.map((r) => ({ ...r, co: odvozeneCo(r, cenik) })) };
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

function pohled(z: Zaklad, cenik: readonly PripravenaPolozka[]): Blok {
  const radky: Radek[] = z.radky.map((r) => {
    const co = odvozeneCo(r, cenik);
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

/** „150 Kč za m²“, „150 Kč celkem“: možnosti nejasné ceny. */
function cenaText(c: Cena, co: Co | null): string {
  const castka = `${cisloText(c.halere * 10)}\u00a0Kč`;
  if (c.za === 'radek') return `${castka} celkem`;
  return `${castka} za ${co !== null && co.druh === 'cenik' ? NAZVY_JEDNOTEK[co.polozka.jednotka] : 'jednotku'}`;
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
    if (!nejasny(`radky.${i}.cena`, r.cena, `${nazev}: `, (c) => cenaText(c, co)) && r.cena === null && co?.druh === 'volny') {
      vysledek.push({ slot: `radky.${i}.cena`, text: `${nazev}: za kolik?` });
    }
  });
  return vysledek;
}
