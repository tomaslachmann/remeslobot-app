import type { ApiProvider, EvaluateTestSuite, TestCase } from 'promptfoo';
import type { ExportDocument, ExportItem } from './exportDocument.ts';
import type { JudgeKind } from './kinds/JudgeKind.ts';
import { judgeKind } from './kinds/registry.ts';

/**
 * Sada promptfoo nad exportem `*.judgments.json` (#565, `format_version` 1). Místní poskytovatel bez volání
 * modelu vrátí posuzovanou odpověď, aby ji šlo číst v prohlížeči promptfoo (#717), a prázdná odpověď (Bára
 * mlčela) posouzení neblokuje; každou položku posoudí
 * `llm-rubric` soudcem z `defaultTest.options.provider`. Vlastní soudce tvrzení nemá, takže výchozí
 * soudce promptfoo se nikdy nepoužije.
 *
 * Sol dostane totéž co dnešní soudci a ve stejném pořadí zpráv, zařizují to moduly v `kinds/`.
 * TODO(#601): po srovnání #568 sem přidat důkazy (`evidence`). Zakladatel 7. 11. 2026: „Až po srovnání
 * #568 (Recommended)“. Dnešní soudci je nevidí a rozhovor by šel dvakrát až třikrát.
 */

/**
 * Hodnota `llm-rubric`. `rubricPrompt` ji nepoužívá, tvrzení jdou přes `vars`. Text z exportu tu být nesmí:
 * `file://…` nebo `package:…` by promptfoo spustil v procesu s klíčem.
 */
const RUBRIC = 'Posuzuje se podle rubricPrompt položky.';

export const ANSWER_PROVIDER_ID = 'remeslobot:answer';

export const NO_ANSWER = '(žádná odpověď)';

/**
 * Odpověď pro výstupní sloupec. Text se hledá podle `item_id` v mapě, nejde přes proměnnou testu: promptfoo
 * by proměnnou začínající `file://` načetl v procesu s klíčem. Soudce výstup nečte, `rubricPrompt` ho nepoužívá.
 */
function answerProvider(items: readonly ExportItem[]): ApiProvider {
  const answers = new Map(items.map((item) => [item.id, item.text.join('\n')]));

  return {
    id: () => ANSWER_PROVIDER_ID,
    callApi: async (_prompt, context) => ({ output: answers.get(String(context?.vars?.item_id)) || NO_ANSWER }),
  };
}

/** `judge` se posílá Solu; `not_generated` věta nevznikla; `not_judged` položku nejde posoudit. */
export type ItemState = 'judge' | 'not_generated' | 'not_judged';

export function itemState(item: ExportItem): ItemState {
  if (item.status === 'not_generated') {
    return 'not_generated';
  }

  return judgeKind(item.kind) === undefined || item.claims.length === 0 ? 'not_judged' : 'judge';
}

/** Proměnné testu: co soudce dostane, plus druh a tvrzení pro obal soudce. */
export function judgeVars(item: ExportItem, kind: JudgeKind): Record<string, string | string[]> {
  return { item_id: item.id, kind: kind.name, claims: item.claims, instructions: kind.instructions(), ...kind.vars(item) };
}

function testCase(item: ExportItem): TestCase {
  const kind = judgeKind(item.kind)!;

  return {
    description: item.id,
    vars: judgeVars(item, kind),
    // Bez `disableVarExpansion` by promptfoo pole textů `claims` rozložil na samostatné testy, jeden
    // na tvrzení: obal by místo pole dostal text a věta s více tvrzeními by se platila vícekrát.
    options: { rubricPrompt: kind.rubricPrompt, disableVarExpansion: true },
    assert: [{ type: 'llm-rubric', value: RUBRIC }],
  };
}

export function buildSuite(document: ExportDocument, judge: ApiProvider): EvaluateTestSuite & { tests: TestCase[] } {
  if (document.format_version !== 1) {
    throw new Error(`Neznámá verze exportu ${String(document.format_version)}, soudce čte jen format_version 1.`);
  }
  if (!Array.isArray(document.runs)) {
    throw new Error('Export nemá seznam běhů `runs`, nejde poznat, jestli je úplný.');
  }

  return {
    description: 'Soudce Sol nad exportem evalů (#566)',
    prompts: ['{{ item_id }}'],
    providers: [answerProvider(document.items)],
    defaultTest: { options: { provider: judge } },
    tests: document.items.filter((item) => itemState(item) === 'judge').map(testCase),
  };
}
