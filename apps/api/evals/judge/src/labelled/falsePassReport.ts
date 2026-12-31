import { cell, notJudgedLine, spendText } from '../summary.ts';
import { answersOf, SMALL_DENOMINATOR, type ClaimResult, type FalsePassResult, type LabelledRow, type Scope, type Share } from './falsePass.ts';

/** Shrnutí běhu nad označenou sadou (#567): vždy počty, nejen procenta, a výslovně malý jmenovatel. */

const HEADING = '## Soudce nad označenou sadou (false-pass rate, #567)';

/** Delší než buňka tabulky běhu: poznámka člověka a důvod se v seznamu nesmí uříznout. */
const LONG_CELL = 1000;

const number = (value: number) => value.toFixed(1).replace('.', ',');

function counted({ count, of, not_judged, share }: Share): string {
  if (not_judged > 0) {
    return `${count} z ${of} posouzených, ${not_judged} neposouzeno, podíl se neuvádí`;
  }

  return `${count} z ${of}${share === null ? '' : ` (${number(share * 100)} %)`}`;
}

function countRows(name: string, { by_label: { fails, holds } }: Scope): string[] {
  return [
    `| ${name} | \`fails\` | **${fails.holds}** | ${fails.fails} | ${fails.unsure} | ${fails.not_judged} |`,
    `| ${name} | \`holds\` | ${holds.holds} | **${holds.fails}** | ${holds.unsure} | ${holds.not_judged} |`,
  ];
}

function scopeLine(name: string, { false_pass, unsure, answers }: Scope): string {
  const falsePass =
    false_pass.of === 0
      ? 'false-pass nejde spočítat, žádná položka se značkou `fails` nemá verdikt `holds` ani `fails`.'
      : `false-pass ${counted(false_pass)}.`;
  const small =
    false_pass.share !== null && false_pass.small_denominator
      ? ` **Malý jmenovatel** (${false_pass.of}, pod ${SMALL_DENOMINATOR}): jedna položka hýbe podílem o ${number(100 / false_pass.of)} procentního bodu, ber to jen orientačně.`
      : '';

  return `- **${name}:** ${falsePass}${small} \`unsure\` z posouzených (do false-pass se nepočítá): u značky \`fails\` ${counted(unsure.fails)}, u \`holds\` ${counted(unsure.holds)}. Značka \`fails\`: položek ${answers.fails.items}, různých odpovědí ${answers.fails.answers}.`;
}

function falsePassList(result: FalsePassResult): string[] {
  if (result.false_passes.length === 0) {
    return ['Mezi posouzenými položkami není žádná falešně puštěná.'];
  }

  return [
    '| Položka | Druh | Případ | Tvrzení | Poznámka člověka | Důvod soudce |',
    '|---|---|---|---|---|---|',
    ...result.false_passes.map(
      (item) => `| ${[item.id, item.kind, item.not_delivered_to_customer ? `${item.case} (nedoručeno zákazníkovi)` : item.case, item.claims.join('; '), item.human_note ?? '–', item.sol_reason === '' ? '–' : item.sol_reason].map((text) => cell(text, LONG_CELL)).join(' | ')} |`,
    ),
  ];
}

function notJudgedList(rows: LabelledRow[]): string[] {
  const list = rows.filter((row) => row.outcome === 'not_judged');
  if (list.length === 0) {
    return [];
  }

  return [`### Neposouzené položky (${list.length})`, '', ...list.map((row) => `- ${cell(row.id)}: ${cell(row.sol_reason)}`), ''];
}

function labelsOrigin(rows: LabelledRow[]): string {
  const proposed = rows.filter((row) => row.label_proposed_by_agent).length;

  return proposed === 0 ? `Značky dal člověk slepě, položek ${rows.length}.` : `Položek ${rows.length}, u ${proposed} z nich značku navrhl agent: nejsou to slepé značky člověka.`;
}

/** Tabulka, podíly a falešně puštěné položky jednoho výsledku. */
function resultLines(result: FalsePassResult): string[] {
  const notDelivered: [string, Scope][] = result.not_delivered_to_customer.answers.items === 0 ? [] : [['z toho nedoručené zákazníkovi', result.not_delivered_to_customer]];
  const scopes: [string, Scope][] = [['celkem', result.total], ...Object.entries(result.by_kind), ...notDelivered];

  return [
    '| Rozsah | Značka člověka | Soudce `holds` | Soudce `fails` | `unsure` | neposouzeno |',
    '|---|---|---|---|---|---|',
    ...scopes.flatMap(([name, scope]) => countRows(name, scope)),
    '',
    ...scopes.map(([name, scope]) => scopeLine(name, scope)),
    '',
    `### Falešně puštěné položky (${result.false_passes.length})`,
    '',
    ...falsePassList(result),
    '',
  ];
}

/** Jen případy s chybou, počet je z posouzených. `unsure` je tu chyba také: soudce značku nepotvrdil. „Všechny špatně“ až od dvou posouzených. */
function caseLines(byCase: Record<string, Scope>): string[] {
  const rows = Object.entries(byCase).flatMap(([name, { by_label: { fails, holds }, answers }]) => {
    const unsure = fails.unsure + holds.unsure;
    const wrong = fails.holds + holds.fails + unsure;
    const notJudged = fails.not_judged + holds.not_judged;
    const judged = answers.items - notJudged;
    const label = judged > 1 && wrong === judged ? `**${cell(name)}: všechny špatně**` : cell(name);

    return wrong === 0 ? [] : [`| ${label} | ${wrong} z ${judged} | ${fails.holds} | ${holds.fails} | ${unsure} | ${notJudged} |`];
  });

  return rows.length === 0 ? ['Žádná posouzená položka nemá chybu.', ''] : ['| Případ | Chyb z posouzených | Falešně puštěno | Falešně odmítnuto | `unsure` | neposouzeno |', '|---|---|---|---|---|---|', ...rows, ''];
}

const claimLines = (claim: string, result: ClaimResult): string[] => [`## Tvrzení: ${cell(claim)}`, '', ...resultLines(result), '### Chyby po případech', '', ...caseLines(result.by_case)];

/** Sada se značkou ke každému tvrzení má za každé tvrzení vlastní oddíl a žádný společný výsledek. */
export function falsePassMarkdown(result: FalsePassResult | { by_claim: Record<string, ClaimResult> }, rows: LabelledRow[], spend: number | null, reason: string | null): string {
  const { items, answers } = answersOf(rows);
  const lines = [
    HEADING,
    '',
    ...(reason === null ? [] : [notJudgedLine(reason), '']),
    `${labelsOrigin(rows)} ${spendText(spend)} Výsledek nic neblokuje a sada se nesmí použít k ladění instrukcí soudce.`,
    '',
    `Položka je dvojice odpověď + tvrzení a položky nejsou nezávislé pokusy: položek ${items}, různých odpovědí ${answers}. Jedna odpověď může pohnout podílem víc než jedna položka.`,
    '',
    'Tučně: u značky `fails` je soudce `holds` falešně puštěno, u značky `holds` je soudce `fails` falešně odmítnuto.',
    '',
    ...('by_claim' in result ? Object.entries(result.by_claim).flatMap(([claim, own]) => claimLines(claim, own)) : resultLines(result)),
    ...notJudgedList(rows),
  ];

  return `${lines.join('\n').trimEnd()}\n`;
}
