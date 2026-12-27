// Výrazy GitHub Actions (`${{ … }}`), které lokální CI zná. Každý je vyjmenovaný: neznámý výraz
// je chyba, ne prázdný řetězec, aby lokální běh tiše nedělal něco jiného než Actions.

export type ExpressionContext = {
  // Základní revize: u PR cílová větev, u commitu v main jeho předchozí stav (scripts/ci-local/target.ts).
  baseSha: string;
};

export type JobState = {
  // Některý předchozí krok jobu selhal.
  failed: boolean;
  // Běh byl přerušen (Ctrl-C) nebo job překročil timeout-minutes.
  cancelled: boolean;
};

export type Condition = (state: JobState) => boolean;

const values: Record<string, (context: ExpressionContext) => string> = {
  // Základ jobu legal-texts. `github.sha` platí jen při ručním běhu bez události s base nebo
  // before; lokální běh má základ vždy (PR, nebo commit a jeho rodič).
  'github.event.pull_request.base.sha || github.event.before || github.sha': (context) => context.baseSha,
  // Výběr testů Integration (#834): bez revizí PR běží celá sada, což je lokálně správně.
  'github.event.pull_request.base.sha': () => '',
  'github.event.pull_request.head.sha': () => '',
  'github.run_attempt': () => '1',
};

// Stavové funkce z `if:` (https://docs.github.com/actions/learn-github-actions/expressions#status-check-functions).
const conditions: Record<string, Condition> = {
  'success()': (state) => !state.failed && !state.cancelled,
  'failure()': (state) => state.failed && !state.cancelled,
  'always()': () => true,
  'cancelled()': (state) => state.cancelled,
  '!cancelled()': (state) => !state.cancelled,
  'failure() || cancelled()': (state) => state.failed || state.cancelled,
  // Integration v jobu api: na Actions celou sadu pouští job integration, který lokální CI
  // vynechává (workflow.ts), takže tady běží vždy.
  "!cancelled() && (github.event_name == 'pull_request' || github.event_name == 'push')": (state) => !state.cancelled,
};

const EXPRESSION = /\$\{\{\s*(.*?)\s*\}\}/g;

// Dosadí známé výrazy do textu kroku (run, env, with).
export function substitute(text: string, context: ExpressionContext, where: string): string {
  return text.replace(EXPRESSION, (_match, expression: string) => {
    const value = values[expression];
    if (!value) throw new Error(`${where}: lokální CI nezná výraz \${{ ${expression} }} (doplň ho do scripts/ci-local/expressions.ts).`);
    return value(context);
  });
}

// Podmínka `if:` kroku; bez ní platí success() jako v Actions.
export function condition(text: string | undefined, where: string): Condition {
  const expression = (text ?? 'success()').trim().replace(/^\$\{\{\s*(.*?)\s*\}\}$/, '$1');
  const found = conditions[expression];
  if (!found) throw new Error(`${where}: lokální CI nezná podmínku if: ${text} (doplň ji do scripts/ci-local/expressions.ts).`);
  return found;
}
