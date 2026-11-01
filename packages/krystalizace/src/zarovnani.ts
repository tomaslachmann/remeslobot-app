// Zarovnání po sobě jdoucích přepisů. Rozpoznávač smí přepsat starší slova: převést číslovky
// na číslice („hodina a půl“ → „1,5 hodiny“), doplnit interpunkci, opravit tvar slova. Pozice
// v přepisu (hranice spotřebované části, pauzy) se proto nepočítají v tokenech, ale v atomech:
// normalizovaných jednotkách řeči, které se mezi přepisy zarovnají editační vzdáleností.

import { kvantita } from './cisla.js';
import { shodaKmenu } from './shoda.js';
import { slovo, type Token } from './text.js';

/**
 * Atom: slovo bez diakritiky, množství („#1500:h“ pro „hodina a půl“ i „1,5 hodiny“)
 * nebo čas („@08:30“). `od`/`do` jsou indexy tokenů (do exkluzivně).
 */
export interface Atom {
  readonly klic: string;
  readonly od: number;
  readonly do: number;
}

/** Rozloží tokeny na atomy. Interpunkce a znaky mimo čísla atomy nejsou. */
export function atomy(tokeny: readonly Token[]): Atom[] {
  const vysledek: Atom[] = [];
  let i = 0;
  while (i < tokeny.length) {
    const t = tokeny[i];
    if (t === undefined) break;
    if (t.druh === 'hodiny') {
      vysledek.push({ klic: `@${t.klic}`, od: i, do: i + 1 });
      i++;
      continue;
    }
    if (t.druh === 'slovo' || t.druh === 'cislo') {
      const pred = slovo(tokeny[i - 1]);
      const q = kvantita(tokeny, i, pred === 'po' || pred === 'za');
      if (q !== null && q.konec > i) {
        vysledek.push({ klic: `#${q.tisiciny}:${q.jednotka ?? ''}`, od: i, do: q.konec });
        i = q.konec;
        continue;
      }
      vysledek.push({ klic: t.klic, od: i, do: i + 1 });
    }
    i++;
  }
  return vysledek;
}

/** Počet atomů, které celé leží před tokenem `token`. */
export function atomuPred(a: readonly Atom[], token: number): number {
  let n = 0;
  while (n < a.length && (a[n]?.do ?? Infinity) <= token) n++;
  return n;
}

/** Stejné slovo i po drobné opravě rozpoznávačem („Horák“ → „Horáková“). Čísla a časy jen přesně. */
function sedi(a: string, b: string): boolean {
  if (a === b) return true;
  if (a.startsWith('#') || b.startsWith('#') || a.startsWith('@') || b.startsWith('@')) return false;
  return shodaKmenu(a, b);
}

/** Šířka pásu kolem diagonály: kolik atomů smí rozpoznávač mezi dvěma přepisy vložit nebo smazat. */
const PAS = 16;

/**
 * Společný konec, od kterého se zarovnání nepočítá. Musí být dost dlouhý, aby to nebyla náhoda:
 * nová řeč na konci smí končit stejným slovem jako starý přepis.
 */
const MIN_KONEC = 8;

/**
 * Převede pozice (počty atomů od začátku) ze starého přepisu do nového.
 *
 * Starý přepis se celý zarovná na začátek nového (slova za jeho koncem jsou nová řeč) s cenou
 * 1 za vložení, smazání a záměnu atomu. Ze stejně dobrých konců vyhrává delší, protože
 * rozpoznávač slova spíš přepisuje než maže. Pozice se převede před nová slova vložená
 * na jejím místě, takže vložená slova patří do čerstvé části a znovu se naparsují.
 *
 * Společný začátek a dlouhý společný konec (revize uprostřed, žádná nová řeč) se nezarovnávají.
 * Zbytek se počítá jen v pásu ±16 atomů kolem diagonály, takže revize na začátku dlouhého
 * přepisu stojí O(n), ne O(n·m).
 */
export function prevedPozice(stare: readonly Atom[], nove: readonly Atom[], pozice: readonly number[]): number[] {
  // společný začátek se nemění (běžný případ: rozpoznávač jen přidal slovo)
  let p0 = 0;
  while (p0 < stare.length && p0 < nove.length && stare[p0]?.klic === nove[p0]?.klic) p0++;
  if (p0 === stare.length) return pozice.map((p) => Math.min(p, p0));

  // dlouhý společný konec: rozpoznávač přepsal něco uprostřed a nic nepřidal
  let k0 = 0;
  while (k0 < stare.length - p0 && k0 < nove.length - p0 && stare[stare.length - 1 - k0]?.klic === nove[nove.length - 1 - k0]?.klic) k0++;
  if (k0 < MIN_KONEC) k0 = 0;

  const a = stare.slice(p0, stare.length - k0).map((x) => x.klic);
  const b = nove.slice(p0, nove.length - k0).map((x) => x.klic);
  const naJ = k0 > 0 ? zarovnejCele(a, b) : zarovnejNaZacatek(a, b);
  const n = a.length;
  const posun = nove.length - stare.length;
  return pozice.map((p) => {
    if (p <= p0) return p;
    if (p - p0 > n) return p + posun;
    return p0 + (naJ[p - p0] ?? b.length);
  });
}

/** Tabulka editační vzdálenosti v pásu kolem diagonály. Mimo pás je nekonečno. */
function pasovaTabulka(a: readonly string[], b: readonly string[], k: number): (i: number, j: number) => number {
  const n = a.length;
  const sirka = 2 * k + 1;
  const d = new Float64Array((n + 1) * sirka).fill(Infinity);
  const v = (i: number, j: number): number => {
    const o = j - i + k;
    return o < 0 || o >= sirka || j < 0 || j > b.length ? Infinity : (d[i * sirka + o] ?? Infinity);
  };
  for (let i = 0; i <= n; i++) {
    for (let j = Math.max(0, i - k); j <= Math.min(b.length, i + k); j++) {
      let x: number;
      if (i === 0) x = j;
      else if (j === 0) x = i;
      else {
        const zamena = v(i - 1, j - 1) + (sedi(a[i - 1] ?? '', b[j - 1] ?? '') ? 0 : 1);
        x = Math.min(zamena, v(i - 1, j) + 1, v(i, j - 1) + 1);
      }
      d[i * sirka + (j - i + k)] = x;
    }
  }
  return v;
}

/** Zpětný průchod od (n, konec): pro každý řádek i nejmenší j na cestě. */
function cesta(a: readonly string[], b: readonly string[], v: (i: number, j: number) => number, konec: number): number[] {
  const n = a.length;
  const naJ = new Array<number>(n + 1).fill(0);
  let i = n;
  let j = konec;
  naJ[i] = j;
  while (i > 0 || j > 0) {
    if (i > 0 && j > 0 && v(i, j) === v(i - 1, j - 1) + (sedi(a[i - 1] ?? '', b[j - 1] ?? '') ? 0 : 1)) {
      i--;
      j--;
    } else if (i > 0 && v(i, j) === v(i - 1, j) + 1) {
      i--;
    } else {
      j--;
    }
    naJ[i] = j;
  }
  return naJ;
}

/** `a` celé na začátek `b`; konec v `b` se vybere (ze stejně dobrých delší). */
function zarovnejNaZacatek(a: readonly string[], b: readonly string[]): number[] {
  const n = a.length;
  // když rozpoznávač hodně smazal, pás se rozšíří, aby konec `a` v `b` vůbec existoval
  const k = Math.max(PAS, n - b.length);
  const v = pasovaTabulka(a, b, k);
  let konec = Math.max(0, n - k);
  for (let j = konec + 1; j <= Math.min(b.length, n + k); j++) if (v(n, j) <= v(n, konec)) konec = j;
  return cesta(a, b, v, konec);
}

/** `a` celé na celé `b` (za oběma je společný konec). */
function zarovnejCele(a: readonly string[], b: readonly string[]): number[] {
  const k = Math.max(PAS, Math.abs(a.length - b.length));
  return cesta(a, b, pasovaTabulka(a, b, k), b.length);
}
