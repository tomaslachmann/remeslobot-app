/**
 * Texty oddílu Přístupy v Účtu (#1636, story #82, příběhy 18 a 22). Tykání. Znění druhů přístupu (co Bára vidí,
 * co ne, co se smaže a co bez něj nejde) je v modulech druhů; všechny texty jsou volby agenta ke schválení
 * zakladatelem. Kód z nich nic neskládá z přirozeného jazyka, jen je skládá do řádků.
 */
export const accessTexts = {
  title: 'Přístupy',
  loading: 'Načítám přístupy',
  turnOnImpossible: 'V téhle verzi aplikace přístup zapnout nejde.',
  /** Po vypnutí (#1636, UC-4): aplikace povolení systému sama nezruší. */
  alsoInPhoneSettings: 'Povolení jde vypnout i v nastavení telefonu.',
  turnedOn: (title: string) => `${title}: přístup zapnutý.`,
  turnedOff: (title: string) => `${title}: přístup vypnutý.`,

  sheetTitle: (title: string) => `Vypnout přístup: ${title}?`,
  sheetConfirm: 'Vypnout',
  sheetCancel: 'Zrušit',
} as const;
