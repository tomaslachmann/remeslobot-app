import { mixHex } from './mix';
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
  /** Okraj ovládání (pole, čip, segment) a dráha vypnutého přepínače. */
  control: '#e2e2e2',
  /** Vypnuté primary a okraj vypnutého outline. */
  disabled: '#d6d6d6',
  /** Tlumená linka: okraj nezaškrtnutého zaškrtávátka a podtržení ceny. */
  mutedLine: '#c4c4c4',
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
  /** Tlumený text na inkoustu: bílá 75 % na inkoustu (zkratka dne v dlaždici dneška). */
  onInkSoft: textColor(mixHex(palette.ink, palette.paper, 0.75)),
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
  /** Primary a mikrofon při stisku. */
  inkPressed: fillColor('#000000'),
  /** Dráha vypnutého přepínače. */
  track: fillColor(palette.control),
  /** Pilulka Šuplík nad aurou v hlavičce rozhovoru: papír na 85 % (`rgba(255,255,255,.85)`). */
  paperOnAura: fillColor('#ffffffd9'),
  /**
   * Papír na 90 % (`rgba(255,255,255,.9)`): zámek nahrávání nad prosvíceným spodkem, pilulka
   * Báry a volby zakázek nad podkladem místnosti (17a).
   */
  paperOnGlow: fillColor('#ffffffe6'),
  /** Rozhovor pod spodním listem ztmavne (prototyp Šuplíku, `rgba(20,20,30,.3)`). */
  scrim: fillColor('#14141e4d'),
} as const;

export const baseLine = {
  /** Oddělovače a okraje karet. */
  divider: lineColor(palette.line),
  /** Okraj prázdného pole, čipu a segmentu. */
  control: lineColor(palette.control),
  /** Okraj nezaškrtnutého zaškrtávátka. */
  checkbox: lineColor(palette.mutedLine),
  /** Okraj aktivního pole, zaškrtnutého políčka a outline tlačítka. */
  strong: lineColor(palette.ink),
  /** Oddělovač řádků uvnitř karty widgetu (patička má plný `divider`). */
  subtle: lineColor('#f1f1f1'),
  /** Okraj bubliny Báry v místnosti. */
  bubble: lineColor('#e6e6e6'),
  /** Úchyt spodního listu. */
  handle: lineColor('#dddddd'),
  /** Podtržení ceny s jednotkou v ceníku (obrazovka 11f). */
  priceUnderline: lineColor(palette.mutedLine),
  /** Čárkovaný okraj prázdného stavu. */
  empty: lineColor(palette.disabled),
} as const;

/**
 * Vypnuté ovládání. Kontrast 4.5 : 1 nemá a mít nemusí (WCAG 1.4.3 neaktivní prvky vyjímá),
 * proto vypnutý text není mezi barvami textu a bere ho jen registr vzhledu vypnutého prvku.
 */
export const disabledColors = {
  /** Podklad vypnutého primary. */
  fill: fillColor(palette.disabled),
  /** Okraj vypnutého outline. */
  line: lineColor(palette.disabled),
  /** Text vypnutého secondary a outline. */
  text: textColor('#b0b0b0'),
} as const;
