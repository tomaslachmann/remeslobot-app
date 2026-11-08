import { answersOf } from '../labelled/falsePass.ts';
import { cell } from '../summary.ts';
import { unstablePairs, type ClaimRow, type JudgeResult, type Naturalness } from './compare.ts';
import type { JudgeSpend } from './spend.ts';

/**
 * Markdown srovnání do popisu PR (#568), jeden blok na starého soudce. Rozdíl se jen ukazuje: nic se
 * tu nedoporučuje, soudci se podle toho neladí a nikdo nedostane nová pravidla.
 */

const CELL = 400;

const number = (value: number | null, digits = 2) => (value === null ? '–' : value.toFixed(digits).replace('.', ','));

export const usd = (microusd: number | null) => (microusd === null ? 'neznámá' : `${(microusd / 1e6).toFixed(6)} USD`);

const verdictText = (verdict: ClaimRow['old'], reason: string) => `\`${verdict ?? '–'}\`${reason === '' ? '' : `: ${reason}`}`;

const labelText = ({ label, same_context }: ClaimRow) => (label === null ? 'neurčeno' : `\`${label}\`${same_context === false ? ' (jiná data pro soudce)' : ''}`);

const answers = (rows: ClaimRow[]) => answersOf(rows).answers;

export function summaryRow({ judge, rows }: JudgeResult, spend: JudgeSpend | undefined): string {
  const compared = rows.filter((row) => row.state !== 'not_compared');
  const differ = rows.filter((row) => row.state === 'differ');
  const models = spend === undefined || spend.models.length === 0 ? '–' : spend.models.join(', ');
  const cost = spend === undefined ? 'bez volání' : `${usd(spend.microusd)}, volání ${spend.calls}`;

  return `| ${judge.name} | ${models} | ${compared.length} | ${rows.filter((row) => row.state === 'agree').length} | **${differ.length}** | ${rows.length - compared.length} | ${answers(compared)} / ${answers(differ)} | ${cost} |`;
}

function transitions(rows: ClaimRow[]): string {
  const counts = new Map<string, number>();
  for (const row of rows) {
    const key = `starý \`${row.old}\`, Sol \`${row.sol}\``;
    counts.set(key, (counts.get(key) ?? 0) + 1);
  }

  return [...counts.entries()].sort(([a], [b]) => (a < b ? -1 : 1)).map(([key, count]) => `${key}: ${count}`).join('; ');
}

/**
 * Jen tam, kde je značka člověka nad stejným textem, tvrzením i daty pro soudce; ostatní jsou neurčeno.
 * Značka nad jinými daty (jiný den, jiná zpráva řemeslníka) se hlásí zvlášť a nepočítá se.
 */
function truthLines(rows: ClaimRow[]): string[] {
  const compared = rows.filter((row) => row.state !== 'not_compared');
  const known = compared.filter((row) => row.label !== null && row.same_context !== false);
  const otherData = compared.filter((row) => row.label !== null && row.same_context === false).length;
  const otherLine = otherData === 0 ? [] : [`Značka nad jinými daty pro soudce: ${otherData}, nepočítá se.`];
  if (known.length === 0) {
    return [`Značka člověka: u žádného z ${compared.length} porovnaných tvrzení není nad stejnými daty, všechno je neurčeno.`, ...otherLine];
  }
  const bad = known.filter((row) => row.label === 'fails');
  const good = known.filter((row) => row.label === 'holds');

  return [
    `Značka člověka: ${known.length} tvrzení z ${compared.length} (různých odpovědí ${answers(known)}), zbytek je neurčeno.`,
    `- Značka \`fails\` (${bad.length}, odpovědí ${answers(bad)}): starý pustil ${bad.filter((row) => row.old === 'holds').length}, Sol pustil ${bad.filter((row) => row.sol === 'holds').length}.`,
    `- Značka \`holds\` (${good.length}, odpovědí ${answers(good)}): starý odmítl ${good.filter((row) => row.old === 'fails').length}, Sol odmítl ${good.filter((row) => row.sol === 'fails').length}.`,
    `- \`unsure\` (do false-pass nejde): starý ${known.filter((row) => row.old === 'unsure').length}, Sol ${known.filter((row) => row.sol === 'unsure').length}.`,
    ...otherLine,
  ];
}

function naturalnessLines(name: string, value: Naturalness | null): string[] {
  if (value === null) {
    return [];
  }
  if (value.compared === 0) {
    return [`\`naturalness\` (${name}): nejde porovnat, obě známky nemá žádná položka (bez známky ${value.missing}).`];
  }

  return [
    `\`naturalness\` (${name}, 1 až 5, není to verdikt): položek ${value.compared} (různých odpovědí ${value.answers}), bez jedné ze známek ${value.missing}. Stejně ${value.same}, o 1 ${value.off_by_one}, o víc ${value.off_more}. Průměr starý ${number(value.mean_old)}, Sol ${number(value.mean_sol)}, průměrný rozdíl ${number(value.mean_gap)}.`,
  ];
}

function differenceTable(rows: ClaimRow[]): string[] {
  if (rows.length === 0) {
    return ['Rozdíly: žádné.'];
  }

  return [
    '| Případ | Tvrzení | Odpověď | Starý soudce | Sol | Značka člověka |',
    '|---|---|---|---|---|---|',
    ...rows.map((row) => `| ${[row.case, row.claim, row.text.join(' / '), verdictText(row.old, row.old_reason), verdictText(row.sol, row.sol_reason), labelText(row)].map((text) => cell(text, CELL)).join(' | ')} |`),
  ];
}

function notComparedLines(rows: ClaimRow[]): string[] {
  const list = rows.filter((row) => row.state === 'not_compared');
  if (list.length === 0) {
    return [];
  }
  const counts = new Map<string, number>();
  for (const row of list) {
    counts.set(row.why ?? '', (counts.get(row.why ?? '') ?? 0) + 1);
  }

  return [`**Neporovnáno ${list.length}, nic z toho není shoda:** ${[...counts.entries()].map(([why, count]) => `${cell(why)} (${count})`).join('; ')}.`];
}

/** Blok jednoho starého soudce. */
export function judgeBlock(result: JudgeResult): string[] {
  const { judge, rows, naturalness } = result;
  const differ = rows.filter((row) => row.state === 'differ');

  return [
    `### ${judge.name}`,
    '',
    ...(differ.length === 0 ? [] : [`Rozdíly podle verdiktů: ${transitions(differ)}.`, '']),
    `Různé verdikty u téže dvojice text + tvrzení v tomto srovnání: starý ${unstablePairs(rows, (row) => row.old)}, Sol ${unstablePairs(rows, (row) => row.sol)}.`,
    '',
    ...truthLines(rows),
    '',
    ...naturalnessLines(judge.name, naturalness),
    ...(naturalness === null ? [] : ['']),
    ...notComparedLines(rows),
    ...(rows.some((row) => row.state === 'not_compared') ? [''] : []),
    ...differenceTable(differ),
    '',
  ];
}

export const SUMMARY_HEADER = ['| Starý soudce | Model | Tvrzení porovnaná | Shoda | Rozdíl | Neporovnáno | Různých odpovědí (porovnané / s rozdílem) | Útrata starého |', '|---|---|---|---|---|---|---|---|'];

/** Společná věta každého výstupu. */
export const READING = 'Rozdíl neznamená chybu starého soudce a Sol nemá předem pravdu. Položky téže odpovědi nejsou nezávislé pokusy, proto i počty různých odpovědí.';
