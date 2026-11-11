/**
 * Slova podle rodu účtu (#992): `female`, `male` a `unknown` pro účet, který rod nemá, i pro rod,
 * který aplikace nezná (novější server). Rod se ze jména neodvozuje, přichází ze serveru.
 */
export type ByGender<T> = Readonly<Partial<Record<string, T>>> & { readonly unknown: T };

/** Slova pro rod `gender`; bez rodu nebo s neznámým rodem `unknown`. */
export const inGender = <T>(words: ByGender<T>, gender: string | null | undefined): T => words[gender ?? 'unknown'] ?? words.unknown;
