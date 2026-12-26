import { readFileSync } from 'node:fs';

type Definition = { examples: unknown[]; properties: Record<string, { enum: unknown[] }> };

const contracts = new URL('../../../../../../packages/contracts/', import.meta.url);

export const readContract = (path: string): unknown => JSON.parse(readFileSync(new URL(path, contracts), 'utf8'));

/** Definice ze schématu `phone/{file}.json`. */
export function definition(file: string, name: string): Definition {
  const found = (readContract(`phone/${file}.json`) as { $defs: Record<string, Definition> }).$defs[name];
  if (!found) throw new Error(`Schéma phone/${file}.json nemá ${name}.`);

  return found;
}

/** Příklad ze schématu; shodu příkladů s typy hlídá `packages/contracts/src/phone/phone.test.ts`. */
export const example = <T>(file: string, name: string, index = 0) => definition(file, name).examples[index] as T;
