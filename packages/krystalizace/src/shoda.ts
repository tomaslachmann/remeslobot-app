// Fuzzy shoda lidí a položek ceníku s ohledem na české skloňování.

import type { Clovek, PolozkaCeniku } from './typy.js';
import { holy } from './text.js';

/** Optimal string alignment (Damerau–Levenshtein bez opakovaných transpozic). */
function vzdalenost(a: string, b: string): number {
  if (a === b) return 0;
  const m = a.length;
  const n = b.length;
  let pred2: number[] = [];
  let pred: number[] = Array.from({ length: n + 1 }, (_, j) => j);
  for (let i = 1; i <= m; i++) {
    const radek: number[] = [i];
    for (let j = 1; j <= n; j++) {
      const cena = a[i - 1] === b[j - 1] ? 0 : 1;
      let v = Math.min((pred[j] ?? 0) + 1, (radek[j - 1] ?? 0) + 1, (pred[j - 1] ?? 0) + cena);
      if (i > 1 && j > 1 && a[i - 1] === b[j - 2] && a[i - 2] === b[j - 1]) {
        v = Math.min(v, (pred2[j - 2] ?? 0) + 1);
      }
      radek.push(v);
    }
    pred2 = pred;
    pred = radek;
  }
  return pred[n] ?? Math.max(m, n);
}

/** Pádové tvary jednoho slova jména, bez diakritiky. */
export function tvaryJmena(slovo: string): string[] {
  const w = holy(slovo);
  if (w.length < 2) return [w];
  const tvary = new Set<string>([w]);
  const pridej = (kmen: string, koncovky: readonly string[]): void => {
    for (const k of koncovky) tvary.add(kmen + k);
  };
  if (w.endsWith('ova') || (w.endsWith('a') && slovo.toLowerCase().endsWith('á'))) {
    // Horáková → Horákové, Horákovou; Černá → Černé, Černou
    pridej(w.slice(0, -1), ['e', 'ou']);
  } else if (w.endsWith('a')) {
    // Svoboda → Svobody, Svobodovi, Svobodu, Svobodou; Jana → Janě, Janu
    pridej(w.slice(0, -1), ['y', 'ovi', 'e', 'u', 'ou', 'o', 'i']);
  } else if (w.endsWith('y') && slovo.toLowerCase().endsWith('ý')) {
    // Černý → Černého, Černému, Černém, Černým
    pridej(w.slice(0, -1), ['eho', 'emu', 'em', 'ym']);
  } else if (w.endsWith('i') || w.endsWith('e')) {
    // Jiří → Jiřího, Jiřímu; Kočí
    pridej(w, ['ho', 'mu', 'm']);
  } else if (w.endsWith('o')) {
    pridej(w.slice(0, -1), ['a', 'ovi', 'em', 'u']);
  } else {
    // Novák → Nováka, Novákovi, Novákem, Nováku; Marek → Marka; Němec → Němce
    const kmeny = [w];
    if (w.endsWith('ek')) kmeny.push(w.slice(0, -2) + 'k');
    if (w.endsWith('ec')) kmeny.push(w.slice(0, -2) + 'c');
    for (const k of kmeny) pridej(k, ['a', 'ovi', 'em', 'u', 'e']);
  }
  return [...tvary];
}

/** Skóre slova proti tvarům: 1 přesně, 0,8 o jeden znak, 0,6 o dva u dlouhých slov. */
function skoreSlova(slovo: string, tvary: readonly string[]): number {
  let nejlepsi = 0;
  for (const t of tvary) {
    // vzdálenost je aspoň rozdíl délek; nad dva znaky je skóre nula
    if (Math.abs(slovo.length - t.length) > 2) continue;
    const d = vzdalenost(slovo, t);
    const delka = Math.min(slovo.length, t.length);
    const s = d === 0 ? 1 : d === 1 && delka >= 5 ? 0.8 : d === 2 && delka >= 8 ? 0.6 : 0;
    if (s > nejlepsi) nejlepsi = s;
  }
  return nejlepsi;
}

const PRAH = 0.75;
const ODSTUP = 0.15;

export interface Shoda<T> {
  /** Jedna možnost = jednoznačná shoda, víc = nejasné. */
  readonly moznosti: readonly T[];
  /** Kolik slov úseku shoda spotřebovala (od začátku). */
  readonly slov: number;
}

export interface PripravenyClovek {
  readonly clovek: Clovek;
  readonly slova: readonly (readonly string[])[];
}

export function pripravLidi(lide: readonly Clovek[]): readonly PripravenyClovek[] {
  return lide.map((clovek) => ({
    clovek,
    slova: clovek.jmeno
      .split(/[\s,.]+/)
      .filter((s) => s.length > 1)
      .map(tvaryJmena),
  }));
}

const KONCOVKY = ['ami', 'emi', 'ech', 'ich', 'ach', 'ovi', 'ove', 'ova', 'ou', 'em', 'um', 'u', 'y', 'e', 'a', 'i', 'o'];
const NEVYZNAMNA = new Set(['a', 's', 'se', 'na', 'do', 'z', 'ze', 'v', 've', 'k', 'o', 'pro', 'bez', 'od']);

/** Hrubý kmen slova pro shodu položek: „vinylu“ → „vinyl“, „lišty“ → „list“. */
export function kmen(slovo: string): string {
  let w = holy(slovo);
  for (const k of KONCOVKY) {
    if (w.endsWith(k) && w.length - k.length >= 3) {
      w = w.slice(0, -k.length);
      break;
    }
  }
  return w;
}

/**
 * Stejné slovo i po drobné odchylce: shodný začátek aspoň čtyř znaků („horak“ a „horakova“)
 * nebo o jeden znak jiné slovo aspoň pěti znaků. Pro kmeny položek i pro zarovnání přepisů.
 */
export function shodaKmenu(a: string, b: string): boolean {
  if (a === b) return true;
  if (Math.min(a.length, b.length) >= 4 && (a.startsWith(b) || b.startsWith(a))) return true;
  return Math.min(a.length, b.length) >= 5 && Math.abs(a.length - b.length) <= 1 && vzdalenost(a, b) <= 1;
}

export interface PripravenaPolozka {
  readonly polozka: PolozkaCeniku;
  /** Kmeny každého názvu (název a aliasy). */
  readonly nazvy: readonly (readonly string[])[];
}

function kmenyNazvu(nazev: string): string[] {
  return nazev
    .split(/[\s,.()/-]+/)
    .map(holy)
    .filter((s) => s.length > 0 && !NEVYZNAMNA.has(s) && !/^\d/.test(s))
    .map(kmen);
}

export function pripravCenik(cenik: readonly PolozkaCeniku[]): readonly PripravenaPolozka[] {
  return cenik.map((polozka) => ({
    polozka,
    nazvy: [polozka.nazev, ...(polozka.aliasy ?? [])].map(kmenyNazvu),
  }));
}

// ---------- znalost slov (cache fuzzy shody) ----------

/**
 * Co víme o jednom slově přepisu vůči lidem a ceníku firmy. Obyčejná data (JSON), aby šla
 * uložit v paměti stabilizátoru a každé slovo se porovnávalo s cache jen jednou za nahrávku.
 */
export interface ZnalostSlova {
  /** `[index člověka, skóre]` pro lidi se skóre aspoň na prahu shody. */
  readonly lide: readonly (readonly [number, number])[];
  /** `[index položky, index názvu, index slova v názvu]`, kde kmen slova sedí na slovo názvu. */
  readonly polozky: readonly (readonly [number, number, number])[];
}

/** Znalost slov podle klíče slova (malá písmena bez diakritiky). */
export type Slovnik = Readonly<Record<string, ZnalostSlova>>;

/** Hledání lidí a položek nad připravenými daty firmy, se slovníkem jako cache. */
export interface Hledani {
  readonly lide: readonly PripravenyClovek[];
  readonly cenik: readonly PripravenaPolozka[];
  znalost(klic: string): ZnalostSlova;
  /** Slovník včetně slov, která přibyla; stejný objekt, když žádné nepřibylo. */
  slovnik(): Slovnik;
}

function spocitejZnalost(klic: string, lide: readonly PripravenyClovek[], cenik: readonly PripravenaPolozka[]): ZnalostSlova {
  const zLidi: [number, number][] = [];
  lide.forEach((c, i) => {
    let s = 0;
    for (const tvary of c.slova) s = Math.max(s, skoreSlova(klic, tvary));
    if (s >= PRAH) zLidi.push([i, s]);
  });
  const k = kmen(klic);
  const zCeniku: [number, number, number][] = [];
  cenik.forEach((p, pi) => {
    p.nazvy.forEach((nazev, ni) => {
      nazev.forEach((slovoNazvu, si) => {
        if (shodaKmenu(k, slovoNazvu)) zCeniku.push([pi, ni, si]);
      });
    });
  });
  return { lide: zLidi, polozky: zCeniku };
}

export function hledani(lide: readonly PripravenyClovek[], cenik: readonly PripravenaPolozka[], slovnik: Slovnik): Hledani {
  let nove: Record<string, ZnalostSlova> | null = null;
  const vlastni = (o: object, k: string): boolean => Object.prototype.hasOwnProperty.call(o, k);
  return {
    lide,
    cenik,
    znalost(klic) {
      if (vlastni(slovnik, klic)) {
        const z = slovnik[klic];
        if (z !== undefined) return z;
      }
      if (nove !== null && vlastni(nove, klic)) {
        const z = nove[klic];
        if (z !== undefined) return z;
      }
      const z = spocitejZnalost(klic, lide, cenik);
      nove ??= {};
      nove[klic] = z;
      return z;
    },
    slovnik() {
      return nove === null ? slovnik : { ...slovnik, ...nove };
    },
  };
}

/** Největší skóre slova proti někomu z lidí (0, když nikdo není na prahu). */
export function jeJmeno(klic: string, h: Hledani): number {
  let s = 0;
  for (const [, skore] of h.znalost(klic).lide) s = Math.max(s, skore);
  return s;
}

/**
 * Najde člověka na začátku úseku slov (bez diakritiky). Zkusí dvě slova („Jana Horáková“),
 * pak jedno. Vrací null, když první slovo nikomu nepatří.
 */
export function najdiCloveka(slova: readonly string[], h: Hledani): Shoda<Clovek> | null {
  const prvni = slova[0];
  if (prvni === undefined) return null;
  const skore1 = new Map<number, number>(h.znalost(prvni).lide);
  if (skore1.size === 0) return null;
  let skore = skore1;
  let slov = 1;
  const druhe = slova[1];
  if (druhe !== undefined) {
    const skore2 = new Map<number, number>();
    for (const [i, s2] of h.znalost(druhe).lide) {
      const s1 = skore1.get(i);
      if (s1 !== undefined) skore2.set(i, s1 + s2);
    }
    if (skore2.size > 0) {
      skore = skore2;
      slov = 2;
    }
  }
  const nejlepsi = Math.max(...skore.values());
  const moznosti = [...skore.entries()]
    .filter(([, s]) => s >= nejlepsi - ODSTUP)
    .map(([i]) => i)
    .sort((a, b) => a - b)
    .flatMap((i) => {
      const c = h.lide[i];
      return c === undefined ? [] : [c.clovek];
    });
  return { moznosti, slov };
}

/** Patří slovo do názvu některé položky? */
export function jeSlovoPolozky(klic: string, h: Hledani): boolean {
  return h.znalost(klic).polozky.length > 0;
}

/** Indexy položek, do jejichž názvu patří všechna slova úseku. */
export function spolecnePolozky(klice: readonly string[], h: Hledani): Set<number> {
  const [prvni, ...dalsi] = klice;
  if (prvni === undefined) return new Set();
  let spolecne = new Set<number>(h.znalost(prvni).polozky.map(([p]) => p));
  for (const k of dalsi) {
    if (spolecne.size === 0) break;
    const tohle = new Set<number>(h.znalost(k).polozky.map(([p]) => p));
    spolecne = new Set<number>([...spolecne].filter((p) => tohle.has(p)));
  }
  return spolecne;
}

/**
 * Najde položku ceníku pro souvislý úsek slov. Vyhrává položka, která pokryje nejvíc slov
 * úseku a pak největší část svého názvu. Shoda ve všem = víc možností.
 */
export function najdiPolozku(slova: readonly string[], h: Hledani): Shoda<PolozkaCeniku> | null {
  // položka → název → (kolik slov úseku sedí, která slova názvu jsou trefená)
  const zasahy = new Map<number, Map<number, { slova: Set<number>; nazvu: Set<number> }>>();
  slova.forEach((k, wi) => {
    for (const [p, n, si] of h.znalost(k).polozky) {
      let nazvy = zasahy.get(p);
      if (nazvy === undefined) zasahy.set(p, (nazvy = new Map()));
      let z = nazvy.get(n);
      if (z === undefined) nazvy.set(n, (z = { slova: new Set(), nazvu: new Set() }));
      z.slova.add(wi);
      z.nazvu.add(si);
    }
  });
  const nejlepsi = new Map<number, { pokryto: number; podil: number }>();
  for (const [p, nazvy] of zasahy) {
    let pokryto = 0;
    let podil = 0;
    const nazvyPolozky = h.cenik[p]?.nazvy ?? [];
    for (const [n, z] of [...nazvy.entries()].sort((a, b) => a[0] - b[0])) {
      const delka = nazvyPolozky[n]?.length ?? 0;
      if (delka === 0) continue;
      const pod = z.nazvu.size / delka;
      if (z.slova.size > pokryto || (z.slova.size === pokryto && pod > podil)) {
        pokryto = z.slova.size;
        podil = pod;
      }
    }
    nejlepsi.set(p, { pokryto, podil });
  }
  const maxPokryto = Math.max(0, ...[...nejlepsi.values()].map((s) => s.pokryto));
  if (maxPokryto === 0) return null;
  const maxPodil = Math.max(...[...nejlepsi.values()].filter((s) => s.pokryto === maxPokryto).map((s) => s.podil));
  const moznosti = [...nejlepsi.entries()]
    .filter(([, s]) => s.pokryto === maxPokryto && s.podil === maxPodil)
    .map(([p]) => p)
    .sort((a, b) => a - b)
    .flatMap((p) => {
      const x = h.cenik[p];
      return x === undefined ? [] : [x.polozka];
    });
  return { moznosti, slov: slova.length };
}
