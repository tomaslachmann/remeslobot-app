/**
 * Upozornění na zákaz kontaktu (#1038): zákazník Báře řekl, že od ní zprávy nechce, řemeslníkovi psát
 * smí. Znění rozhodl zakladatel 25. 11. 2026 (story #1562, „Řádek upozornění (Doporučeno)“): „Novák
 * nechce zprávy od Báry. Od tebe mu odejde.“ Při #1565 (14. 12. 2026) zakladatel znění změnil: „Od tebe zpráva odejde.“
 * (Doporučeno). Bez dalšího kroku, odeslání se neblokuje. Jméno je krátké
 * jméno člověka ze serveru (`shortName`).
 *
 * TODO(#457): jméno parťáka („od Báry“) z API; zatím výchozí „Bára“ jako v `roomTexts`.
 */
export const contactRefusalTexts = {
  /** Jen stav: řemeslník v místnosti psát nemůže, tak není co dodat. */
  refused: (name: string) => `${name} nechce zprávy od Báry.`,
  /** Stav a co z toho plyne: zpráva od řemeslníka odejde. */
  notice: (name: string) => `${name} nechce zprávy od Báry. Od tebe zpráva odejde.`,
};
