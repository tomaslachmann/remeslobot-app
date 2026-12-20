/**
 * Texty oddílu Přístupy v Účtu (#1636, story #82, příběhy 18 a 22). Tykání. Znění druhů přístupu (co Bára vidí,
 * co ne, co se smaže a co bez něj nejde) je v modulech druhů; všechny texty jsou volby agenta ke schválení
 * zakladatelem. Kód z nich nic neskládá z přirozeného jazyka, jen je skládá do řádků.
 */
export const accessTexts = {
  title: 'Přístupy',
  loading: 'Načítám přístupy',
  /** Vypnutý přístup nejde z Účtu zapnout (TODO(#1635): zapnutí s dotazem na oprávnění telefonu z karty nabídky). */
  turnOnImpossible: 'Z Účtu to zatím zapnout nejde.',
  /** Hlášení čtečce po vypnutí; `title` je druh přístupu. */
  turnedOff: (title: string) => `${title}: přístup vypnutý.`,

  sheetTitle: (title: string) => `Vypnout přístup: ${title}?`,
  sheetConfirm: 'Vypnout',
  sheetCancel: 'Zrušit',
} as const;
