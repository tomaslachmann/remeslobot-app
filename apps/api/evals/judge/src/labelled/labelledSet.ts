import { readFileSync } from 'node:fs';
import type { ExportDocument, ExportItem } from '../exportDocument.ts';
import { isRecord } from '../record.ts';

/**
 * Ručně označená sada (#567, `format_version` 1) a její tenký převod na položky exportu, aby ji posoudilo
 * totéž jádro jako export z evalů (`suite.ts`, `Judge`, moduly v `kinds/`). Sada není běh evalu, proto
 * `runs` je prázdné. Značku dal člověk; špatně označenou nebo rozbitou položku nikdo
 * neopravuje ani nepřeskakuje, celá sada je pak chyba ještě před útratou.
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
  /** Značka ke každému tvrzení zvlášť, v pořadí `claims`. Má ji celá sada, nebo žádná položka; výsledek se pak počítá po tvrzeních. */
  claim_labels?: HumanLabel[];
  human_note: string | null;
  /** Důkazy z tahu ve tvaru exportu, volitelné: `labelled-v1` je nemá. Soudci jdou přes moduly druhů (#601). */
  evidence?: unknown;
  /** Uložený běh, ze kterého položka je. */
  source_run?: string;
  /** Závěrečný text modelu, který zákazníkovi neodešel: dostal šablonu z kódu (TODO(#104), TODO(#214)). Výsledek ho hlásí zvlášť. */
  not_delivered_to_customer?: true;
  /** Značku navrhl agent, ne člověk slepě. Výsledek to musí říct. */
  label_proposed_by_agent?: true;
};

const isText = (value: unknown): value is string => typeof value === 'string' && value.trim() !== '';

const EVIDENCE_LISTS = ['turns', 'steps', 'actions', 'contexts', 'terminal_tool_results'];

const isEvidence = (value: unknown): boolean => isRecord(value) && EVIDENCE_LISTS.every((list) => Array.isArray(value[list]));

const isLabel = (value: unknown): value is HumanLabel => (HUMAN_LABELS as readonly unknown[]).includes(value);

/** Značka položky musí odpovídat značkám tvrzení stejně, jako se skládá verdikt: `holds`, jen když platí všechna. */
const areClaimLabels = (labels: unknown, claims: string[], itemLabel: unknown): boolean =>
  Array.isArray(labels) && labels.length === claims.length && labels.every(isLabel) && itemLabel === (labels.includes('fails') ? 'fails' : 'holds');

const isTexts = (value: unknown): value is string[] => Array.isArray(value) && value.length > 0 && value.every(isText);

/** Co položce chybí, `null` = je v pořádku. Stejná kontrola pro každý druh, jádro se podle druhu nevětví. */
function problemOf(item: unknown): string | null {
  if (!isRecord(item) || !isText(item.id)) {
    return 'nemá id';
  }
  if (!isText(item.case) || !isText(item.kind)) {
    return `${item.id} nemá případ nebo druh`;
  }
  if (!isTexts(item.claims)) {
    return `${item.id} nemá tvrzení jako neprázdné texty`;
  }
  if (!isTexts(item.text)) {
    return `${item.id} nemá odpověď jako neprázdný text`;
  }
  if (!isRecord(item.context) || Object.keys(item.context).length === 0) {
    return `${item.id} nemá data pro soudce`;
  }
  if (!isLabel(item.human_label)) {
    return `${item.id} nemá značku člověka holds nebo fails`;
  }

  if (item.claim_labels !== undefined && !areClaimLabels(item.claim_labels, item.claims, item.human_label)) {
    return `${item.id} nemá claim_labels jako značku ke každému tvrzení, nebo jim neodpovídá human_label`;
  }

  if (item.evidence !== undefined && !isEvidence(item.evidence)) {
    return `${item.id} nemá důkazy ve tvaru exportu`;
  }

  if (item.not_delivered_to_customer !== undefined && item.not_delivered_to_customer !== true) {
    return `${item.id} nemá not_delivered_to_customer jako true`;
  }

  if (item.label_proposed_by_agent !== undefined && item.label_proposed_by_agent !== true) {
    return `${item.id} nemá label_proposed_by_agent jako true`;
  }

  return item.human_note === null || typeof item.human_note === 'string' ? null : `${item.id} nemá poznámku jako text nebo null`;
}

/** Položky sady ze souboru. Vyhodí chybu u neznámé verze, prázdné sady, rozbité položky i dvou stejných `id`. */
export function readLabelledSet(path: string): LabelledItem[] {
  const set: unknown = JSON.parse(readFileSync(path, 'utf8'));
  if (!isRecord(set) || set.format_version !== 1) {
    throw new Error('neznámá verze označené sady, soudce čte jen format_version 1');
  }
  const items: unknown[] = Array.isArray(set.items) ? set.items : [];
  if (items.length === 0) {
    throw new Error('označená sada je prázdná');
  }
  const problem = items.map(problemOf).find((found) => found !== null);
  if (problem) {
    throw new Error(`položka ${problem}`);
  }
  const labelled = items as LabelledItem[];
  if (new Set(labelled.map((item) => item.id)).size !== labelled.length) {
    throw new Error('označená sada má dvě položky se stejným id');
  }

  if (new Set(labelled.map((item) => item.claim_labels === undefined)).size > 1) {
    throw new Error('claim_labels musí mít všechny položky označené sady, nebo žádná');
  }

  return labelled;
}

/** Pole bere jmenovitě: značka, poznámka, zdroj běhu ani příznak nedoručení se k soudci nedostanou. */
function toExportItem(item: LabelledItem): ExportItem {
  return { id: item.id, case: item.case, run: 1, kind: item.kind, variant: null, status: 'judged', claims: item.claims, text: item.text, context: item.context, ...(item.evidence !== undefined && { evidence: item.evidence }) };
}

export function toExportDocument(items: LabelledItem[]): ExportDocument {
  return { format_version: 1, runs: [], items: items.map(toExportItem) };
}
