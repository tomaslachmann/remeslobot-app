// Registr režimů kontroly vět (`&check=sentence|repair`); bez přepínače se věty nekontrolují.
import { blocking } from './blocking/blocking.ts';
import type { CheckMode } from './check-mode.ts';
import { optimistic } from './optimistic/optimistic.ts';

const modes: readonly CheckMode[] = [blocking, optimistic];

export const checkModeNames = modes.map((mode) => mode.name);

export function checkModeNamed(name: string | null): CheckMode | null {
  if (name === null) return null;
  const mode = modes.find((candidate) => candidate.name === name);
  if (mode === undefined) throw new Error(`Neznámá kontrola ${name} (${checkModeNames.join(', ')})`);
  return mode;
}
