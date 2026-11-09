/**
 * Slova zákazníka jako citát v uvozovkách „…“ (návrh 20a), na kartě předání i poznámky od zákazníka
 * (rozhodnutí zakladatele 8. 11. 2026). Text zůstává, jak ho poslal, jen v uvozovkách.
 */
export const customerQuote = (text: string): string => `„${text}“`;
