import { failureList } from '../red-main/comment.ts';
import type { Failure } from '../red-main/decide.ts';

// Krátký přehled chyb jednoho běhu CI (#1237): spadlé testy z JUnit (stejný seznam, který čte
// revert červeného main) a začátek výstupu kontrol, které shodily job (pint, phpstan).
const MAX_CHECK_LINES = 40;

export interface CheckOutput {
  // Jméno kontroly, např. „pint“.
  name: string;
  // Celý výstup kontroly; prázdný znamená, že prošla.
  output: string;
}

// Pint píše průběh jako řádky samých teček; prázdné a tečkové řádky nic neříkají.
const PROGRESS_LINE = /^[\s.]*$/;

function checkSection({ name, output }: CheckOutput): string {
  const lines = output.split('\n').filter((line) => !PROGRESS_LINE.test(line));
  const shown = lines.slice(0, MAX_CHECK_LINES).join('\n');
  const hidden = lines.length - MAX_CHECK_LINES;
  return [`### ${name}`, `\`\`\`text\n${shown}\n\`\`\``, ...(hidden > 0 ? [`… a dalších ${hidden} řádků v logu běhu.`] : [])].join('\n\n');
}

// Prázdný přehled znamená, že žádná kontrola ani test nenašly chybu v tom, co se sbírá.
export function failureSummary(failures: Failure[], checks: CheckOutput[]): string {
  const sections = [
    ...checks.filter((check) => check.output.trim() !== '').map(checkSection),
    ...(failures.length > 0 ? [failureList(failures)] : []),
  ];
  return sections.length === 0 ? '' : ['## Chyby CI', ...sections].join('\n\n') + '\n';
}
