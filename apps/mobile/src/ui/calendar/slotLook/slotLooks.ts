import { calendarSizes, colors, type FillColor, type LineColor, type TextColor } from '../../theme';

/** Vzhled termínu v kalendáři: podklad, okraj, barvy textu a slovo stavu. */
export type SlotLook = {
  readonly fill: FillColor;
  /** Obrys návrhu; domluvený termín ho nemá. */
  readonly line: LineColor | null;
  readonly title: TextColor;
  readonly detail: TextColor;
  /** Slovo stavu v legendě a pro čtečku (návrh 8b, pravidlo 3: stav nikdy jen barvou). */
  readonly word: string;
  /** Slovo přímo v termínu; domluvený termín je výchozí a slovo nepotřebuje. */
  readonly note: string | null;
};

/**
 * Registr vzhledu termínu v kalendáři (návrh 7f): plný podklad je domluvený termín, obrys je
 * návrh. Den, týden i měsíc berou vzhled odsud a podle stavu se nevětví.
 */
export const slotLooks = {
  agreed: { fill: colors.status.done.background, line: null, title: colors.text.ink, detail: colors.status.done.foreground, word: 'domluveno', note: null },
  proposed: { fill: colors.fill.paper, line: colors.line.strong, title: colors.text.ink, detail: colors.text.gray, word: 'návrh', note: 'návrh' },
} as const satisfies Record<string, SlotLook>;

export type SlotLookName = keyof typeof slotLooks;

/** Obrys termínu podle vzhledu; domluvený termín žádný nemá. */
export const slotOutline = ({ line }: SlotLook) => (line ? { borderWidth: calendarSizes.proposalOutline, borderColor: line } : null);
