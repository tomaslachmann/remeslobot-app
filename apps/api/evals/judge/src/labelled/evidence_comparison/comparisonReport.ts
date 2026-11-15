import { cell, notJudgedLine, spendText, usdText } from '../../summary.ts';
import { SMALL_DENOMINATOR, type Scope } from '../falsePass.ts';
import { difference, type VariantRun, type VerdictChanges } from './comparison.ts';

/** Shrnutí srovnání (#601): pro každou variantu false-pass a falešná odmítnutí, pod tím verdikty, které se změnily. */

const HEADING = '## Soudce: srovnání s důkazy a bez nich (#601)';

function scopeRow(variant: string, name: string, { by_label: { fails, holds }, false_pass }: Scope): string {
  return `| ${variant} | ${name} | **${false_pass.count} z ${false_pass.of}** | **${holds.fails} z ${holds.holds + holds.fails}** | ${fails.unsure + holds.unsure} | ${fails.not_judged + holds.not_judged} |`;
}

function variantRows({ label, result }: VariantRun): string[] {
  return [scopeRow(label, 'celkem', result.total), ...Object.entries(result.by_kind).map(([kind, scope]) => scopeRow(label, kind, scope))];
}

function changesList({ changed }: VerdictChanges, before: string, after: string): string[] {
  if (changed.length === 0) {
    return ['Důkazy nezměnily žádný verdikt.'];
  }

  return [
    `| Položka | Druh | Případ | Značka člověka | ${before} | ${after} |`,
    '|---|---|---|---|---|---|',
    ...changed.map((row) => `| ${[row.id, row.kind, row.case, row.human_label, row.before, row.after].map((text) => cell(text)).join(' | ')} |`),
  ];
}

export function comparisonMarkdown(runs: VariantRun[], changes: VerdictChanges, spend: number | null, reason: string | null): string {
  const before = runs[0]!;
  const after = runs.at(-1)!;
  const notCompared = changes.not_compared === 0 ? '' : `, ${changes.not_compared} položek nešlo porovnat, protože zůstaly neposouzené`;
  const lines = [
    HEADING,
    '',
    ...(reason === null ? [] : [notJudgedLine(reason), '']),
    `Každá varianta posoudila stejných ${before.rows.length} položek stejnými instrukcemi. ${spendText(spend)} Výsledek nic neblokuje a sada se nesmí použít k ladění instrukcí soudce.`,
    '',
    `Útrata po variantách: ${runs.map((run) => `${run.label} ${usdText(run.openai_cost_usd)}`).join(', ')}; rozdíl ${after.label} minus ${before.label}: ${usdText(difference(before.openai_cost_usd, after.openai_cost_usd))}.`,
    '',
    'False-pass: značka `fails`, soudce `holds`. Falešně odmítnuto: značka `holds`, soudce `fails`. Ve jmenovateli jsou verdikty `holds` a `fails`, `unsure` se hlásí zvlášť.',
    '',
    `Méně než ${SMALL_DENOMINATOR} položek ve jmenovateli false-pass znamená malý jmenovatel: rozdíl mezi variantami ber jen orientačně (tady ${after.result.total.false_pass.of}).`,
    '',
    '| Varianta | Rozsah | False-pass | Falešně odmítnuto | `unsure` | neposouzeno |',
    '|---|---|---|---|---|---|',
    ...runs.flatMap(variantRows),
    '',
    `### Verdikty, které důkazy změnily (${changes.changed.length} z ${changes.compared}${notCompared})`,
    '',
    ...changesList(changes, before.label, after.label),
  ];

  return `${lines.join('\n').trimEnd()}\n`;
}
