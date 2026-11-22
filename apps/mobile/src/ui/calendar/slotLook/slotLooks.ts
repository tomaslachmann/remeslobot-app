import { calendarSizes, colors, personColor, personLine, type FillColor, type LineColor, type TextColor, type TypographyRole } from '@/ui/theme';

/** Vzhled termínu v kalendáři: podklad, okraj, barvy textu a slovo stavu. */
export type SlotLook = {
  readonly fill: FillColor;
  /** Obrys návrhu; domluvený termín ho nemá. */
  readonly line: LineColor | null;
  /** Barva začátku a titulku; volno má obojí šedé (návrh 7f). */
  readonly title: TextColor;
  /** Písmo titulku: termín má jméno polotučně, volno obyčejný text (návrh 7f). */
  readonly titleType: TypographyRole;
  readonly detail: TextColor;
  /** Slovo stavu v legendě a pro čtečku (návrh 8b, pravidlo 3: stav nikdy jen barvou). */
  readonly word: string;
  /** Slovo přímo v termínu; domluvený termín je výchozí a slovo nepotřebuje. */
  readonly note: string | null;
};

/** Vzhled a co v něm mění člověk, jehož termín je (návrh 7f: každý člověk má svou barvu). */
type SlotLookEntry = SlotLook & { readonly person: (personId: string) => Partial<SlotLook> };

/**
 * Registr vzhledu termínu v kalendáři (návrh 7f): plný podklad je domluvený termín, obrys je
 * návrh, šedá plocha je volno mezi termíny. Termín člověka má podklad nebo obrys v jeho barvě
 * (`personColor`, 8a); termín bez člověka vypadá jen podle stavu. Den, týden i měsíc berou
 * vzhled odsud a podle stavu se nevětví.
 */
export const slotLooks = {
  agreed: {
    fill: colors.status.done.background,
    line: null,
    title: colors.text.ink,
    titleType: 'calloutStrong',
    detail: colors.status.done.foreground,
    word: 'domluveno',
    note: null,
    person: (personId) => ({ fill: personColor(personId).background, detail: personColor(personId).foreground }),
  },
  proposed: {
    fill: colors.fill.paper,
    line: colors.line.strong,
    title: colors.text.ink,
    titleType: 'calloutStrong',
    detail: colors.text.gray,
    word: 'návrh',
    note: 'návrh',
    person: (personId) => ({ line: personLine(personId) }),
  },
  free: {
    fill: colors.fill.surfaceSoft,
    line: null,
    title: colors.text.gray,
    titleType: 'remark',
    detail: colors.text.gray,
    word: 'volno',
    note: null,
    person: () => ({}),
  },
} as const satisfies Record<string, SlotLookEntry>;

export type SlotLookName = keyof typeof slotLooks;

/** Vzhled `name`, u termínu člověka `personId` v jeho barvě. */
export function slotLookOf(name: SlotLookName, personId?: string): SlotLook {
  const look: SlotLookEntry = slotLooks[name];

  return personId === undefined ? look : { ...look, ...look.person(personId) };
}

/** Obrys termínu podle vzhledu; domluvený termín žádný nemá. */
export const slotOutline = ({ line }: SlotLook) => (line ? { borderWidth: calendarSizes.proposalOutline, borderColor: line } : null);
