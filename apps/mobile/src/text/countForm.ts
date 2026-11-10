/** Slova podle počtu, jak se je skloňuje čeština: nula, jeden, dva až čtyři, pět a víc. */
export type CountForms = { readonly zero: string; readonly one: string; readonly few: string; readonly many: string };

/**
 * Počet se slovem ve správném tvaru („1 položka“, „3 položky“, „14 položek“); nula je celá věta
 * `zero` bez čísla („zatím prázdný“). Tvary dává volající, kód nic neskloňuje.
 */
export const countForm = (count: number, { zero, one, few, many }: CountForms): string => (count === 0 ? zero : `${count} ${count === 1 ? one : count >= 2 && count <= 4 ? few : many}`);
