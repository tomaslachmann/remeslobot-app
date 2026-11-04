/**
 * Základ (návrh 8a): 80 % plochy, text, linky a plochy. Tlačítka barvu nemají, primary je
 * inkoust (8b, pravidlo 4). Šedá je nejsvětlejší povolený text (8b, pravidlo 6).
 */
export const baseColors = {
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
 * Odstíny Základu pro stavy ovládání z komponent návrhu („Komponenty · náš bootstrap“).
 * Nejsou to nové role, jen tlak, vypnutí a okraje prvků.
 */
export const controlColors = {
  /** Text pod nadpisem a nad aurou (14a, 8c). */
  inkSoft: '#3a3a3a',
  /** Primary při stisku. */
  inkPressed: '#000000',
  /** Secondary při stisku. */
  surfacePressed: '#e9e9e9',
  /** Vyplněné pole, vypnuté secondary, proužek s informací. */
  surfaceSoft: '#f7f7f7',
  /** Okraj prázdného pole, čipu a segmentu. */
  controlLine: '#e2e2e2',
  /** Okraj nezaškrtnutého zaškrtávátka. */
  checkboxLine: '#c4c4c4',
  /** Podklad vypnutého primary. */
  disabled: '#d6d6d6',
  /** Text vypnutého secondary a outline. */
  disabledText: '#b0b0b0',
} as const;
