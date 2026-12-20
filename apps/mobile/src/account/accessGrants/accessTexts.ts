/**
 * Texty oddílu Přístupy v Účtu (#1636, story #82, příběhy 18 a 22). Tykání. Znění druhů přístupu (co Bára vidí,
 * co ne a co bez něj nejde) je v modulech druhů; všechny texty jsou volby agenta ke schválení zakladatelem.
 * Kód z nich nic neskládá z přirozeného jazyka, jen je skládá do řádků.
 */
export const accessTexts = {
  title: 'Přístupy',
  loading: 'Načítám přístupy',
  /** Přístup firmy (přesměrování hovorů): vypínač přepne celé firmě. */
  companyScope: 'Platí pro celou firmu, změna se projeví i ostatním.',
  /** Druh, který zatím nejde zapnout z Účtu: zapíná se odpovědí na nabídku od Báry. */
  turnOnLater: 'Zapnout půjde, až ti Bára přístup nabídne.',
  turnedOn: 'Přístup zapnutý.',
  turnedOff: 'Přístup vypnutý.',
} as const;
