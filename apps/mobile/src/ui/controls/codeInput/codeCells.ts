/** Políčko kódu: číslice v něm a jestli je na řadě (aktivní okraj). */
export type CodeCell = { readonly digit: string; readonly active: boolean };

/**
 * Jen číslice z vloženého nebo napsaného textu, nejvýš `length` (kód z SMS je strukturovaný
 * identifikátor; iOS ho nabídne z klávesnice i s mezerou).
 */
export function codeDigits(text: string, length: number): string {
  return text.replace(/\D/g, '').slice(0, length);
}

/** Políčka kódu po číslicích; aktivní je první prázdné, když pole má fokus. */
export function codeCells(code: string, length: number, focused: boolean): readonly CodeCell[] {
  return Array.from({ length }, (_, index) => ({ digit: code[index] ?? '', active: focused && index === code.length }));
}
