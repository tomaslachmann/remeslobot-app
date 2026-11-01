// Fuzzy shoda lidí a položek ceníku s ohledem na české skloňování.

import type { Clovek, PolozkaCeniku } from './typy.js';
import { holy } from './text.js';

/** Optimal string alignment (Damerau–Levenshtein bez opakovaných transpozic). */
export function vzdalenost(a: string, b: string): number {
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

interface PripravenyClovek {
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

/** Skóre jednoho slova proti člověku (nejlepší ze slov jména). */
function skoreCloveka(slovo: string, c: PripravenyClovek): number {
  let s = 0;
  for (const tvary of c.slova) s = Math.max(s, skoreSlova(slovo, tvary));
  return s;
}

/**
 * Najde člověka na začátku úseku slov (bez diakritiky). Zkusí dvě slova („Jana Horáková“),
 * pak jedno. Vrací null, když první slovo nikomu nepatří.
 */
export function najdiCloveka(slova: readonly string[], lide: readonly PripravenyClovek[]): Shoda<Clovek> | null {
  const prvni = slova[0];
  if (prvni === undefined || lide.length === 0) return null;
  const skore1 = lide.map((c) => skoreCloveka(prvni, c));
  if (Math.max(...skore1) < PRAH) return null;
  const druhe = slova[1];
  let skore = skore1;
  let slov = 1;
  if (druhe !== undefined) {
    const skore2 = lide.map((c, i) => {
      const s2 = skoreCloveka(druhe, c);
      return s2 >= PRAH && (skore1[i] ?? 0) >= PRAH ? (skore1[i] ?? 0) + s2 : 0;
    });
    if (Math.max(...skore2) >= 2 * PRAH) {
      skore = skore2;
      slov = 2;
    }
  }
  const nejlepsi = Math.max(...skore);
  const moznosti = lide.filter((_, i) => (skore[i] ?? 0) >= nejlepsi - ODSTUP && (skore[i] ?? 0) >= PRAH);
  return { moznosti: moznosti.map((c) => c.clovek), slov };
}

/** Je slovo něčí jméno (aspoň na prahu)? */
export function jeJmeno(slovo: string, lide: readonly PripravenyClovek[]): number {
  let s = 0;
  for (const c of lide) s = Math.max(s, skoreCloveka(slovo, c));
  return s;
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

function shodaKmenu(a: string, b: string): boolean {
  if (a === b) return true;
  if (Math.min(a.length, b.length) >= 4 && (a.startsWith(b) || b.startsWith(a))) return true;
  return Math.min(a.length, b.length) >= 5 && vzdalenost(a, b) <= 1;
}

interface PripravenaPolozka {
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

/** Patří slovo do názvu některé položky? */
export function jeSlovoPolozky(slovo: string, cenik: readonly PripravenaPolozka[]): boolean {
  const k = kmen(slovo);
  return cenik.some((p) => p.nazvy.some((n) => n.some((s) => shodaKmenu(k, s))));
}

/**
 * Najde položku ceníku pro souvislý úsek slov. Vyhrává položka, která pokryje nejvíc slov
 * úseku a pak největší část svého názvu. Shoda ve všem = víc možností.
 */
export function najdiPolozku(slova: readonly string[], cenik: readonly PripravenaPolozka[]): Shoda<PolozkaCeniku> | null {
  const kmeny = slova.map(kmen);
  const nejlepsi: { pokryto: number; podil: number }[] = [];
  for (const p of cenik) {
    let pokryto = 0;
    let podil = 0;
    for (const nazev of p.nazvy) {
      if (nazev.length === 0) continue;
      const trefene = kmeny.filter((k) => nazev.some((s) => shodaKmenu(k, s))).length;
      const trefenoNazvu = nazev.filter((s) => kmeny.some((k) => shodaKmenu(k, s))).length;
      const pod = trefenoNazvu / nazev.length;
      if (trefene > pokryto || (trefene === pokryto && pod > podil)) {
        pokryto = trefene;
        podil = pod;
      }
    }
    nejlepsi.push({ pokryto, podil });
  }
  const maxPokryto = Math.max(0, ...nejlepsi.map((s) => s.pokryto));
  if (maxPokryto === 0) return null;
  const maxPodil = Math.max(...nejlepsi.filter((s) => s.pokryto === maxPokryto).map((s) => s.podil));
  const moznosti = cenik.filter((_, i) => {
    const s = nejlepsi[i];
    return s !== undefined && s.pokryto === maxPokryto && s.podil === maxPodil;
  });
  return { moznosti: moznosti.map((p) => p.polozka), slov: slova.length };
}
