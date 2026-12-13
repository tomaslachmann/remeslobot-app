/**
 * Podpis první zprávy (#1591): server ho vrací v místnosti (`sign_off`), aplikace ho ukáže pod polem
 * a při odeslání připojí za text po prázdném řádku. Řemeslník, který se podepsal sám stejným
 * řetězcem na konci, podpis podruhé nedostane (přesná shoda konce textu, žádný rozbor jazyka).
 */
export function pendingSignOff(signOff: string | undefined, text: string): string | null {
  if (signOff === undefined || signOff.trim() === '') return null;

  return text.trimEnd().endsWith(signOff) ? null : signOff;
}

/** Text tak, jak odejde: napsaný text, prázdný řádek a podpis, pokud ho zpráva ještě nese. */
export function withSignOff(text: string, signOff: string | undefined): string {
  const pending = pendingSignOff(signOff, text);

  return pending === null ? text : `${text.trimEnd()}\n\n${pending}`;
}
