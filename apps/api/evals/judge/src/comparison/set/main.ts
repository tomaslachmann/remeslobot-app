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
import { instructionsSha, readStoredFile, type StoredFile, type StoredVerdict } from './storedVerdicts.ts';

/**
 * Starý soudce a Sol nad označenou sadou (#568), bez volání modelu. False-pass obou počítá stejný kód
 * z #567 a jen nad položkami, které starý soudce opravdu posoudil. Bez `fails` se starý soudce nemá
 * s kým měřit a výstup to řekne, nedopočítává se nic.
 */

/** Výřez bez `claims_in_call` je z uložených artefaktů před během B, kde `SentenceJudge` soudil celou větu. */
const WHOLE_SENTENCE = '- `SentenceJudge` posuzoval celou větu se všemi tvrzeními jedním voláním, Sol u položky sady dostal jen jedno tvrzení. Odpověď je stejná, otázka ne; týká se to i `naturalness`.';

const CAVEAT = [
  '- U verdiktů mimo dnešní instrukce běžel starý soudce na instrukcích a modelech své doby, Sol později a na novějších; kolik jich je, říká u soudce věta „Dnešní instrukce má N z M verdiktů“.',
  '- U položky s víc uloženými verdikty se bere poslední uložený (podle čísla běhu, v rámci běhu podle pořadí volání), ostatní jsou jen v počtu „různé uložené verdikty“. Opakování jednoho běhu mají stejné číslo běhu, rozhoduje u nich pořadí volání.',
  '- Položky dávek 1 a 2 se vybíraly i podle verdiktů starého soudce: tvrzení, kde se opakované běhy lišily, a tvrzení se špatným verdiktem (PR #600). Jeho čísla jsou tím zatížená v jeho neprospěch, u Solu to neplatí.',
  '- Verdikt je jeden běh, oba soudci kolísají, viz stabilita.',
];

/** U kolika položek dostal starý soudce v rozhodujícím verdiktu víc tvrzení jedním voláním, podle výřezu, ne podle pevného textu. */
function callsCaveat(items: LabelledItem[], stored: StoredFile): string {
  if (Object.values(stored.items).flat().every((verdict) => verdict.claims_in_call === undefined)) {
    return WHOLE_SENTENCE;
  }
  const judges = OLD_JUDGES.map((judge) => {
    // Jako tabulka: u položky rozhoduje poslední uložený verdikt, starší čísla nezatěžují.
    const verdicts = items.filter((item) => item.kind === judge.kind.name && (stored.items[item.id] ?? []).length > 0).map((item) => latest(stored.items[item.id]!));
    const several = verdicts.filter((verdict) => (verdict.claims_in_call ?? 0) > 1).length;
    const unknown = verdicts.filter((verdict) => verdict.claims_in_call === undefined).length;

    return `\`${judge.name}\` u ${several} z ${verdicts.length} verdiktů${unknown === 0 ? '' : ` (u ${unknown} výřez počet neříká)`}`;
  });

  return `- Víc tvrzení jedním voláním dostal ${judges.join(', ')}; Sol u položky sady vždy jen jedno. Kde jich starý dostal víc, je odpověď stejná, otázka ne; týká se to i \`naturalness\`.`;
}

/** Poslední uložený verdikt: `storedVerdicts` řadí podle čísla běhu a v rámci běhu nechá pořadí volání. */
const latest = (stored: StoredVerdict[]) => stored[stored.length - 1]!;

function oldRow(item: LabelledItem, stored: StoredVerdict[]): Row {
  const { verdict, reason, naturalness } = latest(stored);
  const verdicts = [{ claim: item.claims[0]!, verdict, reason }];

  return { id: item.id, case: item.case, kind: item.kind, status: 'judged', sol_pass: passes(verdicts), sol_verdicts: verdicts, sol_reason: reason, naturalness, current_pass: null, cost: null };
}

/** Neposouzené a chybějící se do jmenovatele nepočítají, ale v buňce jsou vidět: nikdy to není úspěch. */
function counted({ count, of, not_judged }: { count: number; of: number; not_judged: number }, missing: number): string {
  const gaps = [...(not_judged === 0 ? [] : [`**neposouzeno ${not_judged}**`]), ...(missing === 0 ? [] : [`**chybí ${missing}**`])].map((gap) => `, ${gap}`).join('');

  return of === 0 ? `nejde spočítat, jmenovatel 0${gaps}` : `${count} z ${of}${gaps}`;
}

/** Chybějící položky běhu podle značky. */
type Missing = { fails: number; holds: number };

/** Falešně odmítnuto má jmenovatel jako false-pass: `holds` + `fails`, `unsure` je ve vlastním sloupci. */
function scopeCells(name: string, { false_pass, by_label, answers }: Scope, missing: Missing = { fails: 0, holds: 0 }): string {
  const { holds } = by_label;
  const rejected = counted({ count: holds.fails, of: holds.holds + holds.fails, not_judged: holds.not_judged }, missing.holds);

  return `| ${name} | ${counted(false_pass, missing.fails)} | ${rejected} | ${by_label.fails.unsure + holds.unsure} | ${answers.fails.answers} / ${answers.answers} |`;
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

/** `source` je jméno výřezu starého soudce, nadepisuje jeho řádek tabulky. */
export function setMarkdown(items: LabelledItem[], stored: StoredFile, source: string, files: (SolFile & { name: string })[]): { text: string; complete: boolean } {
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
    const current = instructionsSha(judge.kind.instructions());
    const several = judged.filter((item) => stored.items[item.id]!.length > 1);
    const disagree = judged.filter((item) => new Set(stored.items[item.id]!.map(({ verdict }) => verdict)).size > 1);
    const oldScope = falsePassResult(labelledRows(judged, judged.map((item) => oldRow(item, stored.items[item.id]!)))).total;
    const ids = new Set(judged.map((item) => item.id));
    const absent = (file: SolFile, label: string) => judged.filter((item) => item.human_label === label && !file.rows.some((row) => row.id === item.id)).length;
    const solScopes = solRows.map(({ file, rows }) => ({ file, scope: falsePassResult(rows.filter((row) => ids.has(row.id))).total, missing: { fails: absent(file, 'fails'), holds: absent(file, 'holds') } }));

    return [
      `### ${judge.name}: false-pass nad položkami, které posoudil`,
      '',
      `Starý soudce má uložený verdikt u ${judged.length} z ${all.length} položek: značka \`fails\` ${ofLabel(judged, 'fails')} z ${ofLabel(all, 'fails')}, \`holds\` ${ofLabel(judged, 'holds')} z ${ofLabel(all, 'holds')}. Dnešní instrukce má ${verdicts.filter((verdict) => verdict.instructions_sha === current).length} z ${verdicts.length} verdiktů. Modely: ${[...new Set(verdicts.map((verdict) => verdict.model))].join(', ') || '–'}. Víc uložených verdiktů má ${several.length} položek, bere se poslední uložený (podle čísla běhu, v rámci běhu podle pořadí volání); různé uložené verdikty u téže položky: ${disagree.length}.`,
      '',
      ...(ofLabel(judged, 'fails') === 0 ? [`**False-pass soudce ${judge.name} se z uložených verdiktů spočítat nedá:** žádná položka se značkou \`fails\` jeho verdikt nemá.`, ''] : []),
      '| Soudce | False-pass | Falešně odmítnuto | `unsure` | Různých odpovědí (`fails` / všech) |',
      '|---|---|---|---|---|',
      scopeCells(`${judge.name} (${source})`, oldScope),
      ...solScopes.map(({ file, scope, missing }) => scopeCells(`Sol \`${file.judge}\`, běh ${file.name}`, scope, missing)),
      '',
    ];
  });
  const listed = results.flatMap(judgeBlock);
  const notJudged = solRows.flatMap(({ file, rows }) => rows.filter((row) => row.outcome === 'not_judged').map(() => file.name));
  // Chybějící položky se počítají u každého běhu: neúplný starší běh se nesmí tiše zúžit na podmnožinu.
  const missing = files.flatMap((file) => {
    const count = items.filter((item) => !file.rows.some((row) => row.id === item.id)).length;

    return count === 0 ? [] : [`běh ${file.name} nemá ${count} položek sady`];
  });
  const reason = [...(notJudged.length > 0 ? [`neposouzené položky Solu: ${notJudged.length}`] : []), ...missing].join('; ');

  const text = `${[
    '## Starý soudce a Sol nad označenou sadou (#568)',
    '',
    ...(reason === '' ? [] : [`**Srovnání není úplné:** ${reason}. Nic z toho není shoda.`, '']),
    READING,
    '',
    '**Co se z toho vyvozovat nesmí:**',
    CAVEAT[0]!,
    callsCaveat(items, stored),
    ...CAVEAT.slice(1),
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
    const { text, complete } = setMarkdown(readLabelledSet(setPath), readStoredFile(storedPath), basename(storedPath), solPaths.map((path) => ({ ...readSolFile(path), name: runName(path) })));
    report(text, summaryFile);

    return complete ? 0 : 1;
  } catch (error) {
    report(`**Srovnání nad sadou nejde udělat:** ${cell(error instanceof Error ? error.message : String(error))}.\n`, summaryFile);

    return 1;
  }
}
