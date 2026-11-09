// Co udělat s červeným během CI na main (#834). Revert jen po opakování, jen kvůli testům a jen
// když commit před ním byl zelený: jinak by automatika vracela cizí PR nebo výpadek infrastruktury.
export interface Failure {
  test: string;
  file: string;
  message: string;
}

export type ParentState = 'success' | 'red' | 'unknown';

export interface RedRun {
  onMain: boolean;
  attempt: number;
  failures: Failure[];
  parent: ParentState;
  alreadyReverted: boolean;
  pullRequest: number | null;
}

export type Decision =
  | { action: 'none'; reason: string }
  | { action: 'rerun' }
  | { action: 'notify'; reason: string }
  | { action: 'revert' };

export function decide(run: RedRun): Decision {
  if (!run.onMain) return { action: 'none', reason: 'běh není push na main' };
  if (run.alreadyReverted) return { action: 'none', reason: 'commit už je vrácený' };
  // Výpadek runneru i nestabilní test zmizí po opakování; teprve druhé selhání něco znamená.
  if (run.attempt === 1) return { action: 'rerun' };
  if (run.failures.length === 0) return { action: 'none', reason: 'nespadl žádný test, jde o chybu infrastruktury nebo statické kontroly' };
  if (run.pullRequest === null) return { action: 'none', reason: 'commit nemá PR' };
  if (run.parent !== 'success') return { action: 'notify', reason: 'předchozí commit na main nebyl zelený, revert by mohl vrátit nevinné PR' };
  return { action: 'revert' };
}
