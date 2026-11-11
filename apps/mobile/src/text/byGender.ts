/**
 * Slova podle rodu účtu (#992): `female`, `male` a `unknown` pro účet, který rod nemá, i pro rod,
 * který aplikace nezná (novější server). Rod se ze jména neodvozuje, přichází ze serveru.
 */
export type ByGender<T> = Readonly<Partial<Record<string, T>>> & { readonly unknown: T };

/** Ženský a mužský tvar; bez rodu se mluví jako dosud, v mužském. */
export const gendered = (female: string, male: string): ByGender<string> => ({ female, male, unknown: male });

/** Slova, která na rodu nezávisí. */
export const ungendered = (text: string): ByGender<string> => ({ unknown: text });

/** Slova pro rod `gender`; bez rodu nebo s neznámým rodem `unknown`. */
export const inGender = <T>(words: ByGender<T>, gender: string | null | undefined): T => words[gender ?? 'unknown'] ?? words.unknown;
