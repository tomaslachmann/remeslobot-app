/** Ruční kontroly tvaru odpovědí. Typ polí hlídá překladač: chybějící nebo přebývající pole neprojde. */
export type Shape<T> = (value: unknown) => value is T;

export const text: Shape<string> = (value) => typeof value === 'string';
export const flag: Shape<boolean> = (value) => typeof value === 'boolean';
export const count: Shape<number> = (value): value is number => Number.isInteger(value) && Number(value) >= 0;

/** Text, který vyhoví všem vzorům. */
export const matching = (...patterns: RegExp[]): Shape<string> =>
  (value): value is string => text(value) && patterns.every((pattern) => pattern.test(value));

export const oneOf = <const T>(...values: readonly T[]): Shape<T> => (value): value is T => values.some((allowed) => allowed === value);

export const either = <A, B>(first: Shape<A>, second: Shape<B>): Shape<A | B> => (value): value is A | B => first(value) || second(value);

export const optional = <T>(shape: Shape<T>): Shape<T | undefined> => either(shape, oneOf(undefined));

export const list = <T>(shape: Shape<T>, min = 0): Shape<T[]> =>
  (value): value is T[] => Array.isArray(value) && value.length >= min && value.every(shape);

export const record: Shape<Record<string, unknown>> = (value): value is Record<string, unknown> =>
  typeof value === 'object' && value !== null && !Array.isArray(value);

/** Objekt právě s těmito poli; neznámé pole schémata kontraktu zakazují. */
export const object = <T>(fields: { [K in keyof T]-?: Shape<T[K]> }): Shape<T> =>
  (value): value is T => record(value)
    && Object.keys(value).every((name) => Object.hasOwn(fields, name))
    && Object.entries<Shape<unknown>>(fields).every(([name, shape]) => shape(value[name]));
