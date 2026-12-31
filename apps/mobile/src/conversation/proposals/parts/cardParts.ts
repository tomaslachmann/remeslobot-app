/** Jedna část karty s výběrem: co se stane, podrobnosti pod tím a štítek vpravo (`mark`), když se o ní už nerozhoduje. */
export type CardPart = { readonly index: number; readonly title: string; readonly detail: string; readonly mark?: string };

/** Věta nad tlačítky, která platí, jen když jsou vybrané všechny části `with` a žádná z `without`. Znění i podmínku dává server. */
export type PartsNote = { readonly text: string; readonly with: readonly number[]; readonly without: readonly number[] };

/** Karta, ze které jde schválit jen vybrané části (#2538). `choosable` jsou pořadí částí, které karta nabízí, z odpovědi serveru. */
export type CardParts = { readonly items: readonly CardPart[]; readonly notes: readonly PartsNote[]; readonly choosable: readonly number[] };

/** Věty, které platí pro vybrané části; stejnou říká karta jednou. */
export const notesFor = (notes: readonly PartsNote[], chosen: readonly number[]): readonly string[] => [
  ...new Set(notes.filter((note) => note.with.every((index) => chosen.includes(index)) && !note.without.some((index) => chosen.includes(index))).map(({ text }) => text)),
];
