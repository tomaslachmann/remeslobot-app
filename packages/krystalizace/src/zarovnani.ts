// Zarovnání po sobě jdoucích přepisů. Rozpoznávač smí přepsat starší slova: převést číslovky
// na číslice („hodina a půl“ → „1,5 hodiny“), doplnit interpunkci, opravit tvar slova. Pozice
// v přepisu (hranice spotřebované části, pauzy) se proto nepočítají v tokenech, ale v atomech:
// normalizovaných jednotkách řeči, které se mezi přepisy zarovnají editační vzdáleností.

import { kvantita } from './cisla.js';
import { vzdalenost } from './shoda.js';
import type { Token } from './text.js';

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
      const q = kvantita(tokeny, i);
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

/** Stejné slovo i po drobné opravě rozpoznávačem („Horák“ → „Horáková“). Čísla jen přesně. */
function sedi(a: string, b: string): boolean {
  if (a === b) return true;
  if (a.startsWith('#') || b.startsWith('#') || a.startsWith('@') || b.startsWith('@')) return false;
  const kratsi = Math.min(a.length, b.length);
  if (kratsi >= 4 && (a.startsWith(b) || b.startsWith(a))) return true;
  return kratsi >= 5 && Math.abs(a.length - b.length) <= 1 && vzdalenost(a, b) <= 1;
}

/**
 * Převede pozice (počty atomů od začátku) ze starého přepisu do nového.
 *
 * Starý přepis se celý zarovná na začátek nového (slova za jeho koncem jsou nová řeč) s cenou
 * 1 za vložení, smazání a záměnu atomu. Ze stejně dobrých konců vyhrává delší, protože
 * rozpoznávač slova spíš přepisuje než maže. Pozice se převede před nová slova vložená
 * na jejím místě, takže vložená slova patří do čerstvé části a znovu se naparsují.
 */
export function prevedPozice(stare: readonly Atom[], nove: readonly Atom[], pozice: readonly number[]): number[] {
  // společný začátek se nemění (běžný případ: rozpoznávač jen přidal slovo)
  let p0 = 0;
  while (p0 < stare.length && p0 < nove.length && stare[p0]?.klic === nove[p0]?.klic) p0++;
  if (p0 === stare.length) return pozice.map((p) => Math.min(p, p0));

  const a = stare.slice(p0).map((x) => x.klic);
  const b = nove.slice(p0).map((x) => x.klic);
  const n = a.length;
  const m = b.length;
  const sirka = m + 1;
  const d = new Array<number>((n + 1) * sirka);
  for (let i = 0; i <= n; i++) d[i * sirka] = i;
  for (let j = 0; j <= m; j++) d[j] = j;
  const v = (i: number, j: number): number => d[i * sirka + j] ?? Infinity;
  for (let i = 1; i <= n; i++) {
    for (let j = 1; j <= m; j++) {
      const zamena = v(i - 1, j - 1) + (sedi(a[i - 1] ?? '', b[j - 1] ?? '') ? 0 : 1);
      d[i * sirka + j] = Math.min(zamena, v(i - 1, j) + 1, v(i, j - 1) + 1);
    }
  }
  let konec = 0;
  for (let j = 1; j <= m; j++) if (v(n, j) <= v(n, konec)) konec = j;

  // zpětný průchod: pro každý řádek i nejmenší j na cestě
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
  return pozice.map((p) => (p <= p0 ? p : p0 + (naJ[Math.min(p - p0, n)] ?? m)));
}
