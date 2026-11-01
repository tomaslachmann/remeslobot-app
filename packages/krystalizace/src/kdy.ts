// Den a čas termínu z řeči: „zítra v osm“, „ve středu v půl deváté“, „patnáctého března ve tři“.

import type { Token } from './text.js';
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

/** „v půl deváté“: řadová číslovka ženského rodu ve 2. pádě. */
const HODINY_RADOVE: Readonly<Record<string, number>> = {
  jedne: 1, druhe: 2, treti: 3, ctvrte: 4, pate: 5, seste: 6, sedme: 7, osme: 8, devate: 9,
  desate: 10, jedenacte: 11, dvanacte: 12,
};

const SLOVA_TERMINU = new Set([
  ...Object.keys(DNY_V_TYDNU), ...Object.keys(RELATIVNI), ...Object.keys(MESICE),
  'termin', 'terminu', 'zamereni', 'zamerit', 'zmerit', 'zamerovat', 'prijedu', 'prijdu', 'prijet',
  'naplanuj', 'naplanovat', 'rano', 'odpoledne', 'vecer', 'dopoledne',
]);

/** Mluví věta o termínu? Pak „v osm“ je čas, ne číslo. */
export function jeTerminova(tokeny: readonly Token[]): boolean {
  return tokeny.some((t) => t.druh === 'hodiny' || (t.druh === 'slovo' && (SLOVA_TERMINU.has(t.klic) || t.klic in RADOVE)));
}

function slovo(t: Token | undefined): string | null {
  return t !== undefined && t.druh === 'slovo' ? t.klic : null;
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
  // „patnáctého“, „dvacátého prvního“, „jednadvacátého“, volitelně měsíc
  let denMesice = RADOVE[k];
  const slozene = /^(jedn|dva|tri|ctyri|pet|sest|sedm|osm|devet)a(dvacateho)$/.exec(k);
  if (denMesice === undefined && slozene) {
    const jed = { jedn: 1, dva: 2, tri: 3, ctyri: 4, pet: 5, sest: 6, sedm: 7, osm: 8, devet: 9 }[slozene[1] ?? 'jedn'] ?? 0;
    denMesice = 20 + jed;
  }
  if (denMesice === undefined) return null;
  j++;
  if ((denMesice === 20 || denMesice === 30) && RADOVE[slovo(tokeny[j]) ?? ''] !== undefined) {
    const doplnek = RADOVE[slovo(tokeny[j]) ?? ''] ?? 0;
    if (doplnek < 10) {
      denMesice += doplnek;
      j++;
    }
  }
  let mesic = MESICE[slovo(tokeny[j]) ?? ''];
  if (mesic !== undefined) j++;
  let rok = zaklad.getUTCFullYear();
  if (mesic === undefined) {
    mesic = zaklad.getUTCMonth() + 1;
    if (denMesice < zaklad.getUTCDate()) mesic += 1;
  } else if (mesic < zaklad.getUTCMonth() + 1 || (mesic === zaklad.getUTCMonth() + 1 && denMesice < zaklad.getUTCDate())) {
    rok += 1;
  }
  if (mesic > 12) {
    mesic = 1;
    rok += 1;
  }
  const d = new Date(Date.UTC(rok, mesic - 1, denMesice));
  if (d.getUTCDate() !== denMesice) return null;
  return { hodnota: iso(d), konec: j };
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
    h = (HODINY_RADOVE[slovo(tokeny[j + 1]) ?? ''] ?? 1) - 1;
    m = 30;
    j += 2;
  } else {
    const c = cislo(tokeny, j);
    if (c === null || c.penezni) return null;
    h = Math.floor(c.hodnota / 1000);
    m = Math.round((c.hodnota % 1000) / 10);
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
