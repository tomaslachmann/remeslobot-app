// Den a čas termínu z řeči: „zítra v osm“, „ve středu v půl deváté“, „patnáctého března ve tři“.

import { slovo, type Token } from './text.js';
import { cislo } from './cisla.js';

const DNY_V_TYDNU: Readonly<Record<string, number>> = {
  pondeli: 1, utery: 2, streda: 3, stredu: 3, ctvrtek: 4, patek: 5, sobota: 6, sobotu: 6,
  nedele: 7, nedeli: 7,
};

const RELATIVNI: Readonly<Record<string, number>> = { dnes: 0, dneska: 0, zitra: 1, pozitri: 2 };

const RADOVE: Readonly<Record<string, number>> = {
  prvniho: 1, druheho: 2, tretiho: 3, ctvrteho: 4, pateho: 5, sesteho: 6, sedmeho: 7, osmeho: 8,
  devateho: 9, desateho: 10, jedenacteho: 11, dvanacteho: 12, trinacteho: 13, ctrnacteho: 14,
  patnacteho: 15, sestnacteho: 16, sedmnacteho: 17, osmnacteho: 18, devatenacteho: 19,
  dvacateho: 20, tricateho: 30,
};

const MESICE: Readonly<Record<string, number>> = {
  ledna: 1, unora: 2, brezna: 3, dubna: 4, kvetna: 5, cervna: 6, cervence: 7, srpna: 8, zari: 9,
  rijna: 10, listopadu: 11, prosince: 12,
};

/** „jednadvacátého“, „jedenatřicátého“. */
const ORDINAL_SLOZENY = /^(jedn|jeden|dva|tri|ctyri|pet|sest|sedm|osm|devet)a(dvacateho|tricateho)$/;
const JEDNOTKY_ORDINALU: Readonly<Record<string, number>> = {
  jedn: 1, jeden: 1, dva: 2, tri: 3, ctyri: 4, pet: 5, sest: 6, sedm: 7, osm: 8, devet: 9,
};

/** „v půl deváté“: řadová číslovka ženského rodu ve 2. pádě. */
const HODINY_RADOVE: Readonly<Record<string, number>> = {
  jedne: 1, druhe: 2, treti: 3, ctvrte: 4, pate: 5, seste: 6, sedme: 7, osme: 8, devate: 9,
  desate: 10, jedenacte: 11, dvanacte: 12,
};

/** Slova, která sama říkají, že jde o termín. */
const SILNA_SLOVA_TERMINU = new Set([
  'termin', 'terminu', 'zamereni', 'zamerit', 'zmerit', 'zamerovat', 'prijedu', 'prijdu', 'prijet',
  'naplanuj', 'naplanovat',
]);

/** Slova dne. O termínu mluví, jen když je ve větě i čas („zítra v osm“); „dneska tři hodiny“ termín není. */
const SLOVA_DNE = new Set([
  ...Object.keys(DNY_V_TYDNU), ...Object.keys(RELATIVNI), ...Object.keys(MESICE), ...Object.keys(RADOVE),
  'rano', 'odpoledne', 'vecer', 'dopoledne',
]);

/** Slovo dne („dneska“, „ve středu“, „ráno“): mimo termín je to výplň. */
export function jeSlovoDne(klic: string): boolean {
  return SLOVA_DNE.has(klic) || ORDINAL_SLOZENY.test(klic);
}

/** Mluví věta o termínu? Pak „v osm“ je čas, ne číslo. */
export function jeTerminova(tokeny: readonly Token[]): boolean {
  let den = false;
  let vCas = false;
  for (let i = 0; i < tokeny.length; i++) {
    const t = tokeny[i];
    if (t === undefined) continue;
    if (t.druh === 'hodiny') return true;
    if (t.druh !== 'slovo') continue;
    if (SILNA_SLOVA_TERMINU.has(t.klic)) return true;
    if (jeSlovoDne(t.klic)) den = true;
    else if (!vCas && (t.klic === 'v' || t.klic === 've') && cas(tokeny, i) !== null) vCas = true;
  }
  return den && vCas;
}

function datumZ(dnes: string): Date {
  const [r = '1970', m = '1', d = '1'] = dnes.split('-');
  return new Date(Date.UTC(Number(r), Number(m) - 1, Number(d)));
}

function iso(d: Date): string {
  return d.toISOString().slice(0, 10);
}

function plusDny(d: Date, n: number): Date {
  return new Date(d.getTime() + n * 86_400_000);
}

export interface Cteni<T> {
  readonly hodnota: T;
  readonly konec: number;
}

/** Den od pozice `i` jako `YYYY-MM-DD`. */
export function den(tokeny: readonly Token[], i: number, dnes: string): Cteni<string> | null {
  let j = i;
  const predlozka = slovo(tokeny[j]);
  if (predlozka === 'v' || predlozka === 've' || predlozka === 'pristi') j++;
  const k = slovo(tokeny[j]);
  if (k === null) return null;
  const zaklad = datumZ(dnes);
  const rel = RELATIVNI[k];
  if (rel !== undefined) return { hodnota: iso(plusDny(zaklad, rel)), konec: j + 1 };
  const dvt = DNY_V_TYDNU[k];
  if (dvt !== undefined) {
    const dnesDvt = zaklad.getUTCDay() === 0 ? 7 : zaklad.getUTCDay();
    let rozdil = (dvt - dnesDvt + 7) % 7;
    if (rozdil === 0) rozdil = 7;
    return { hodnota: iso(plusDny(zaklad, rozdil)), konec: j + 1 };
  }
  if (j !== i) return null;
  // „patnáctého“, „dvacátého prvního“, „jednadvacátého“, „jedenatřicátého“, volitelně měsíc
  let denMesice = RADOVE[k];
  const slozene = ORDINAL_SLOZENY.exec(k);
  if (denMesice === undefined && slozene) {
    denMesice = (JEDNOTKY_ORDINALU[slozene[1] ?? ''] ?? 0) + (RADOVE[slozene[2] ?? ''] ?? 0);
  }
  if (denMesice === undefined) return null;
  j++;
  if (denMesice === 20 || denMesice === 30) {
    const doplnek = RADOVE[slovo(tokeny[j]) ?? ''];
    if (doplnek !== undefined && doplnek < 10) {
      denMesice += doplnek;
      j++;
    }
  }
  const mesic = MESICE[slovo(tokeny[j]) ?? ''];
  if (mesic !== undefined) j++;
  const d = nejblizsiDen(zaklad, denMesice, mesic);
  return d === null ? null : { hodnota: iso(d), konec: j };
}

/**
 * Nejbližší datum od dneška (včetně) s daným dnem v měsíci, které existuje. Bez měsíce se hledá
 * od tohoto měsíce dál („třicátého prvního“ 2. 11. → 31. 12.), s měsícem od letoška dál.
 */
function nejblizsiDen(dnes: Date, den: number, mesic: number | undefined): Date | null {
  const rok = dnes.getUTCFullYear();
  const kroku = mesic === undefined ? 12 : 9;
  for (let krok = 0; krok < kroku; krok++) {
    const r = mesic === undefined ? rok + Math.floor((dnes.getUTCMonth() + krok) / 12) : rok + krok;
    const m = mesic === undefined ? (dnes.getUTCMonth() + krok) % 12 : mesic - 1;
    const d = new Date(Date.UTC(r, m, den));
    if (d.getUTCDate() === den && d.getTime() >= dnes.getTime()) return d;
  }
  return null;
}

function hhmm(h: number, m: number): string {
  return `${String(h).padStart(2, '0')}:${String(m).padStart(2, '0')}`;
}

/** Čas od pozice `i` jako `HH:MM`. Hodiny 1–5 bez „ráno“ jsou odpoledne. */
export function cas(tokeny: readonly Token[], i: number): Cteni<string> | null {
  const t = tokeny[i];
  if (t !== undefined && t.druh === 'hodiny') {
    const [h = 0, m = 0] = t.klic.split(':').map(Number);
    return h <= 24 && m < 60 ? { hodnota: hhmm(h, m), konec: i + 1 } : null;
  }
  const predlozka = slovo(t);
  if (predlozka !== 'v' && predlozka !== 've' && predlozka !== 'od') return null;
  let j = i + 1;
  let h: number;
  let m = 0;
  const dalsi = tokeny[j];
  if (dalsi !== undefined && dalsi.druh === 'hodiny') {
    [h = 0, m = 0] = dalsi.klic.split(':').map(Number);
    j++;
  } else if (slovo(dalsi) === 'pul' && HODINY_RADOVE[slovo(tokeny[j + 1]) ?? ''] !== undefined) {
    // „v půl jedné“ je 12:30 (hodina 0 je poledne), „v půl druhé“ 13:30
    h = (HODINY_RADOVE[slovo(tokeny[j + 1]) ?? ''] ?? 1) - 1 || 12;
    m = 30;
    j += 2;
  } else {
    const c = cislo(tokeny, j);
    if (c === null || c.penezni) return null;
    h = Math.floor(c.hodnota / 1000);
    // „osm a půl“ je zlomek hodiny (8:30), „osm třicet“ jsou minuty za desetinnou čárkou (8:30)
    m = c.uroven === 'zlomek' ? Math.round(((c.hodnota % 1000) * 60) / 1000) : Math.round((c.hodnota % 1000) / 10);
    if (h > 24 || m >= 60) return null;
    j = c.konec;
  }
  const hodin = slovo(tokeny[j]);
  if (hodin === 'hodin' || hodin === 'hodiny' || hodin === 'hodinu' || hodin === 'h') j++;
  const cast = slovo(tokeny[j]);
  if (cast === 'rano' || cast === 'dopoledne') {
    j++;
  } else if (cast === 'odpoledne' || cast === 'vecer') {
    if (h < 12) h += 12;
    j++;
  } else if (h >= 1 && h <= 5) {
    h += 12;
  }
  if (h === 0 && m === 0) return null;
  return { hodnota: hhmm(h, m), konec: j };
}
