import { existsSync, readdirSync, readFileSync } from 'node:fs';
import { join } from 'node:path';
import type { ExportDocument } from '../exportDocument.ts';
import { isRecord } from '../record.ts';
import type { Row } from '../summary.ts';
import { judgeNameOf } from './compare.ts';

/**
 * Soubory jednoho běhu, jak je stáhne `gh run download <id> -D <složka>`. Export, report a volání musí
 * mít stejný název, aby se běhy nedaly smíchat. Co chybí nebo je víckrát, je chyba, ne prázdný výsledek.
 */

export type SolFile = { judge: string; openai_cost_usd: number | null; rows: Row[] };

export type RunFiles = { name: string; document: ExportDocument; sol: SolFile; modelCalls: unknown; report: Record<string, unknown> };

const readJson = (path: string): unknown => JSON.parse(readFileSync(path, 'utf8'));

export function readSolFile(path: string): SolFile {
  if (!existsSync(path)) {
    throw new Error(`chybí verdikty Solu ${path}, Sol neběžel nebo neuložil artefakt \`sol-verdicts\``);
  }
  const file = readJson(path);
  if (!isRecord(file) || !Array.isArray(file.rows)) {
    throw new Error(`${path} nemá seznam verdiktů \`rows\``);
  }

  return { judge: judgeNameOf(file), openai_cost_usd: typeof file.openai_cost_usd === 'number' ? file.openai_cost_usd : null, rows: file.rows as Row[] };
}

export function readRun(directory: string, name: string): RunFiles {
  const reports = join(directory, 'eval-report');
  const exports = existsSync(reports) ? readdirSync(reports).filter((file) => file.endsWith('.judgments.json')) : [];
  if (exports.length !== 1) {
    throw new Error(`v ${reports} má být právě jeden export \`*.judgments.json\`, je jich ${exports.length}`);
  }
  const stem = exports[0]!.slice(0, -'.judgments.json'.length);
  const document = readJson(join(reports, exports[0]!)) as ExportDocument;
  if (document.format_version !== 1 || !Array.isArray(document.runs) || !Array.isArray(document.items)) {
    throw new Error('export nemá format_version 1, `runs` a `items`');
  }

  return {
    name,
    document,
    sol: readSolFile(join(directory, 'sol-verdicts', 'sol-verdicts.json')),
    modelCalls: readJson(join(reports, `${stem}.model-calls.json`)),
    report: readJson(join(reports, `${stem}.json`)) as Record<string, unknown>,
  };
}
