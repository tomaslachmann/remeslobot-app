import { comparisonMain } from './main.ts';
import { freezeMain } from './set/storedVerdicts.ts';
import { setMain } from './set/main.ts';

/**
 * Bez klíče a bez volání modelu (#568):
 * - `export <složka z gh run download> labels/labelled-v1.json`: srovnání nad jedním během;
 * - `freeze <složka artefaktů> labels/labelled-v1.json labels/old-judge-stored-v1.json`: uložit verdikty starého soudce;
 * - `set labels/labelled-v1.json labels/old-judge-stored-v1.json <sol-verdicts.json>...`: srovnání nad sadou, běhy Solu od nejstaršího.
 *
 * TODO(#569): po přepnutí smazat `src/comparison/`, `tests/comparison/` a `labels/old-judge-stored-v1.json`.
 */

const COMMANDS: Record<string, (argv: string[], summaryFile?: string) => number> = { export: comparisonMain, freeze: freezeMain, set: setMain };

const [command = '', ...argv] = process.argv.slice(2);
const run = COMMANDS[command];
if (run === undefined) {
  process.stderr.write(`Neznámý příkaz „${command}“, známé: ${Object.keys(COMMANDS).join(', ')}.\n`);
  process.exitCode = 1;
} else {
  process.exitCode = run(argv, process.env.GITHUB_STEP_SUMMARY);
}
