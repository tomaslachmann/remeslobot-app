import { fillColor, lineColor, textColor } from './roles';

/**
 * Základ (návrh 8a): 80 % plochy, text, linky a plochy. Tlačítka barvu nemají, primary je
 * inkoust (8b, pravidlo 4). Šedá je nejsvětlejší povolený text (8b, pravidlo 6).
 */
const palette = {
  /** Inkoust: text, primary, ikony. */
  ink: '#222222',
  /** Šedá: popisky, původ údaje. */
  gray: '#717171',
  /** Linka: oddělovače, okraje karet. */
  line: '#ebebeb',
  /** Plocha: secondary, složené štítky. */
  surface: '#f2f2f2',
  /** Papír: pozadí, karty. */
  paper: '#ffffff',
} as const;

/**
 * Barvy textu ze Základu. Odstíny pro stavy ovládání jsou z komponent návrhu („Komponenty ·
 * náš bootstrap“); nejsou to nové role, jen tlak, vypnutí a okraje prvků.
 */
export const baseText = {
  ink: textColor(palette.ink),
  /** Text pod nadpisem a nad aurou (14a, 8c). */
  inkSoft: textColor('#3a3a3a'),
  gray: textColor(palette.gray),
  /** Text na inkoustu (primary). */
  onInk: textColor(palette.paper),
} as const;

export const baseFill = {
  paper: fillColor(palette.paper),
  surface: fillColor(palette.surface),
  /** Secondary při stisku. */
  surfacePressed: fillColor('#e9e9e9'),
  /** Vyplněné pole, vypnuté secondary, proužek s informací. */
  surfaceSoft: fillColor('#f7f7f7'),
  /** Primary a zaškrtnuté políčko. */
  ink: fillColor(palette.ink),
  /** Primary při stisku. */
  inkPressed: fillColor('#000000'),
} as const;

export const baseLine = {
  /** Oddělovače a okraje karet. */
  divider: lineColor(palette.line),
  /** Okraj prázdného pole, čipu a segmentu. */
  control: lineColor('#e2e2e2'),
  /** Okraj nezaškrtnutého zaškrtávátka. */
  checkbox: lineColor('#c4c4c4'),
  /** Okraj aktivního pole a zaškrtnutého políčka. */
  strong: lineColor(palette.ink),
} as const;

/**
 * Vypnuté ovládání. Kontrast 4.5 : 1 nemá a mít nemusí (WCAG 1.4.3 neaktivní prvky vyjímá),
 * proto vypnutý text není mezi barvami textu a bere ho jen registr vzhledu vypnutého prvku.
 */
export const disabledColors = {
  /** Podklad vypnutého primary. */
  fill: fillColor('#d6d6d6'),
  /** Text vypnutého secondary a outline. */
  text: textColor('#b0b0b0'),
} as const;
