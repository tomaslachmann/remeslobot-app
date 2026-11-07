import { basename, dirname } from 'node:path';
import type { ExportItem } from '../../exportDocument.ts';
import { falsePassResult, labelledRows, type LabelledRow, type Scope } from '../../labelled/falsePass.ts';
import { readLabelledSet, toExportDocument, type LabelledItem } from '../../labelled/labelledSet.ts';
import { cell, report, type Row } from '../../summary.ts';
import { passes } from '../../verdicts.ts';
import { assertSameRun, byJudge, compareClaims, labelsOf, type ReadOld } from '../compare.ts';
import { OLD_JUDGES } from '../oldJudges/registry.ts';
import { judgeBlock, READING } from '../report.ts';
import { readSolFile, type SolFile } from '../runFiles.ts';
import { readStoredFile, type StoredFile, type StoredVerdict } from './storedVerdicts.ts';

/**
 * Starý soudce a Sol nad označenou sadou (#568), bez volání modelu. False-pass obou počítá stejný kód
 * z #567 a jen nad položkami, které starý soudce opravdu posoudil. Bez `fails` se starý soudce nemá
 * s kým měřit a výstup to řekne, nedopočítává se nic.
 */

const CAVEAT = [
  '**Co se z toho vyvozovat nesmí:**',
  '- Starý soudce běžel na instrukcích a modelech své doby, Sol později a na novějších.',
  '- Položky dávek 1 a 2 se vybíraly i podle verdiktů starého soudce: tvrzení, kde se opakované běhy lišily, a tvrzení se špatným verdiktem (PR #600). Jeho čísla jsou tím zatížená v jeho neprospěch, u Solu to neplatí.',
  '- Verdikt je jeden běh, oba soudci kolísají, viz stabilita.',
];

const latest = (stored: StoredVerdict[]) => stored[stored.length - 1]!;

function oldRow(item: LabelledItem, stored: StoredVerdict[]): Row {
  const { verdict, reason, naturalness } = latest(stored);
  const verdicts = [{ claim: item.claims[0]!, verdict, reason }];

  return { id: item.id, case: item.case, kind: item.kind, status: 'judged', sol_pass: passes(verdicts), sol_verdicts: verdicts, sol_reason: reason, naturalness, current_pass: null, cost: null };
}

/** Neposouzené se do jmenovatele nepočítají, ale v buňce jsou vidět: nikdy to není úspěch. */
function counted({ count, of, not_judged }: { count: number; of: number; not_judged: number }): string {
  const missing = not_judged === 0 ? '' : `, **neposouzeno ${not_judged}**`;

  return of === 0 ? `nejde spočítat, jmenovatel 0${missing}` : `${count} z ${of}${missing}`;
}

function scopeCells(name: string, { false_pass, by_label, answers }: Scope): string {
  return `| ${name} | ${counted(false_pass)} | ${by_label.holds.fails} z ${by_label.holds.holds + by_label.holds.fails + by_label.holds.unsure} | ${by_label.fails.unsure + by_label.holds.unsure} | ${answers.fails.answers} / ${answers.answers} |`;
}

/** Položky, kde se verdikt Solu liší mezi běhy téhož modelu. Běhy jiného modelu se nesrovnávají. */
function solStability(files: { file: SolFile; rows: LabelledRow[] }[]): string[] {
  const models = [...new Set(files.map(({ file }) => file.judge))];

  return models.flatMap((model) => {
    const same = files.filter(({ file }) => file.judge === model);
    if (same.length < 2) {
      return [`- Sol \`${model}\`: jeden běh, stabilita se nedá říct.`];
    }
    const outcomes = new Map<string, Set<string>>();
    for (const { rows } of same) {
      for (const row of rows) {
        outcomes.set(row.id, (outcomes.get(row.id) ?? new Set<string>()).add(row.outcome));
      }
    }
    const inAll = [...outcomes.keys()].filter((id) => same.every(({ rows }) => rows.some((row) => row.id === id)));
    const changed = inAll.filter((id) => outcomes.get(id)!.size > 1);

    return [`- Sol \`${model}\` v ${same.length} bězích: verdikt se změnil u ${changed.length} z ${inAll.length} položek${changed.length === 0 ? '' : ` (${changed.join(', ')})`}.`];
  });
}

export function setMarkdown(items: LabelledItem[], stored: StoredFile, files: (SolFile & { name: string })[]): { text: string; complete: boolean } {
  if (files.length === 0) {
    throw new Error('chybí verdikty Solu nad sadou');
  }
  const covered = items.filter((item) => (stored.items[item.id] ?? []).length > 0);
  const readOld: ReadOld = (item: ExportItem) => {
    const list = stored.items[item.id] ?? [];

    return list.length === 0 ? null : { verdicts: [{ claim: item.claims[0]!, verdict: latest(list).verdict, reason: latest(list).reason }], naturalness: latest(list).naturalness };
  };
  const exportItems = toExportDocument(items).items;
  files.forEach((file) => assertSameRun(exportItems, file.rows));
  const newest = files[files.length - 1]!;
  const claims = compareClaims(exportItems, newest.rows, labelsOf(items), readOld);
  const { results } = byJudge(exportItems, newest.rows, claims, readOld);
  const solRows = files.map((file) => ({ file, rows: labelledRows(items.filter((item) => file.rows.some((row) => row.id === item.id)), file.rows.filter((row) => items.some((item) => item.id === row.id))) }));

  const judgeSections = OLD_JUDGES.flatMap((judge) => {
    const all = items.filter((item) => item.kind === judge.kind.name);
    const judged = covered.filter((item) => item.kind === judge.kind.name);
    const ofLabel = (list: LabelledItem[], label: string) => list.filter((item) => item.human_label === label).length;
    const verdicts = judged.flatMap((item) => stored.items[item.id]!);
    const disagree = judged.filter((item) => new Set(stored.items[item.id]!.map(({ verdict }) => verdict)).size > 1);
    const oldScope = falsePassResult(labelledRows(judged, judged.map((item) => oldRow(item, stored.items[item.id]!)))).total;
    const ids = new Set(judged.map((item) => item.id));
    const solScopes = solRows.map(({ file, rows }) => ({ file, scope: falsePassResult(rows.filter((row) => ids.has(row.id))).total }));

    return [
      `### ${judge.name}: false-pass nad položkami, které posoudil`,
      '',
      `Starý soudce má uložený verdikt u ${judged.length} z ${all.length} položek: značka \`fails\` ${ofLabel(judged, 'fails')} z ${ofLabel(all, 'fails')}, \`holds\` ${ofLabel(judged, 'holds')} z ${ofLabel(all, 'holds')}. Dnešní instrukce má ${verdicts.filter((verdict) => verdict.instructions_current).length} z ${verdicts.length} verdiktů. Modely: ${[...new Set(verdicts.map((verdict) => verdict.model))].join(', ') || '–'}. Různé uložené verdikty u téže položky: ${disagree.length}.`,
      '',
      ...(ofLabel(judged, 'fails') === 0 ? [`**False-pass soudce ${judge.name} se z uložených verdiktů spočítat nedá:** žádná položka se značkou \`fails\` jeho verdikt nemá.`, ''] : []),
      '| Soudce | False-pass | Falešně odmítnuto | `unsure` | Různých odpovědí (`fails` / všech) |',
      '|---|---|---|---|---|',
      scopeCells(`${judge.name} (uložené)`, oldScope),
      ...solScopes.map(({ file, scope }) => scopeCells(`Sol \`${file.judge}\`, běh ${file.name}`, scope)),
      '',
    ];
  });
  const listed = results.flatMap(judgeBlock);
  const notJudged = solRows.flatMap(({ file, rows }) => rows.filter((row) => row.outcome === 'not_judged').map(() => file.name));
  const missing = items.filter((item) => !newest.rows.some((row) => row.id === item.id)).length;
  const reason = [...(notJudged.length > 0 ? [`neposouzené položky Solu: ${notJudged.length}`] : []), ...(missing > 0 ? [`poslední běh Solu nemá ${missing} položek sady`] : [])].join('; ');

  const text = `${[
    '## Starý soudce a Sol nad označenou sadou (#568)',
    '',
    ...(reason === '' ? [] : [`**Srovnání není úplné:** ${reason}. Nic z toho není shoda.`, '']),
    READING,
    '',
    ...CAVEAT,
    '',
    ...judgeSections,
    '### Stabilita',
    '',
    ...solStability(solRows),
    '',
    `### Rozdíly po tvrzeních proti poslednímu běhu Solu (\`${newest.judge}\`)`,
    '',
    ...listed.map((line) => (line.startsWith('### ') ? `#### ${line.slice(4)}` : line)),
  ].join('\n').trimEnd()}\n`;

  return { text, complete: reason === '' };
}

/** Složka běhu z `gh run download <id> -D <id>`: `<id>/sol-verdicts/sol-verdicts.json`. */
const runName = (path: string) => basename(dirname(dirname(path)));

/** `<sada> <uložené verdikty> <sol-verdicts.json>...` od nejstaršího běhu. Vrací kód ukončení. */
export function setMain(argv: string[], summaryFile?: string): number {
  const [setPath, storedPath, ...solPaths] = argv;
  try {
    if (!setPath || !storedPath) {
      throw new Error('chybí sada nebo uložené verdikty');
    }
    const { text, complete } = setMarkdown(readLabelledSet(setPath), readStoredFile(storedPath), solPaths.map((path) => ({ ...readSolFile(path), name: runName(path) })));
    report(text, summaryFile);

    return complete ? 0 : 1;
  } catch (error) {
    report(`**Srovnání nad sadou nejde udělat:** ${cell(error instanceof Error ? error.message : String(error))}.\n`, summaryFile);

    return 1;
  }
}
