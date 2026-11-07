import { readFileSync } from 'node:fs';
import type { ExportDocument, ExportItem } from '../exportDocument.ts';
import { isRecord } from '../record.ts';

/**
 * Ručně označená sada (#567, `format_version` 1) a její tenký převod na položky exportu, aby ji posoudilo
 * totéž jádro jako export z evalů (`suite.ts`, `SolJudge`, moduly v `kinds/`). Sada není běh evalu, proto
 * `runs` je prázdné a dnešní verdikt žádný. Značku dal člověk; špatně označenou položku nikdo neopravuje
 * ani nepřeskakuje, celá sada je pak chyba.
 */

export const HUMAN_LABELS = ['holds', 'fails'] as const;

export type HumanLabel = (typeof HUMAN_LABELS)[number];

export type LabelledItem = {
  id: string;
  case: string;
  kind: string;
  claims: string[];
  text: string[];
  context: unknown;
  human_label: HumanLabel;
  human_note: string | null;
};

function isLabelled(item: unknown): item is LabelledItem {
  return isRecord(item) && (HUMAN_LABELS as readonly unknown[]).includes(item.human_label);
}

/** Položky sady ze souboru. Vyhodí chybu u neznámé verze, prázdné sady, chybné značky i dvou stejných `id`. */
export function readLabelledSet(path: string): LabelledItem[] {
  const set: unknown = JSON.parse(readFileSync(path, 'utf8'));
  if (!isRecord(set) || set.format_version !== 1) {
    throw new Error('neznámá verze označené sady, soudce čte jen format_version 1');
  }
  const items: unknown[] = Array.isArray(set.items) ? set.items : [];
  if (items.length === 0) {
    throw new Error('označená sada je prázdná');
  }
  const wrong = items.find((item) => !isLabelled(item));
  if (wrong !== undefined) {
    throw new Error(`položka ${String(isRecord(wrong) ? wrong.id : wrong)} nemá značku člověka holds nebo fails`);
  }
  const labelled = items as LabelledItem[];
  if (new Set(labelled.map((item) => item.id)).size !== labelled.length) {
    throw new Error('označená sada má dvě položky se stejným id');
  }

  return labelled;
}

function toExportItem(item: LabelledItem): ExportItem {
  return { id: item.id, case: item.case, run: 1, kind: item.kind, variant: null, status: 'judged', claims: item.claims, text: item.text, current_verdict: null, context: item.context };
}

export function toExportDocument(items: LabelledItem[]): ExportDocument {
  return { format_version: 1, runs: [], items: items.map(toExportItem) };
}
