import { redact } from '../redact.ts';
import type { Row } from '../summary.ts';
import { passes } from '../verdicts.ts';
import { HUMAN_LABELS, type HumanLabel, type LabelledItem } from './labelledSet.ts';

/**
 * False-pass rate soudce nad ručními značkami (#567): kolikrát Sol pustil špatnou odpověď jako správnou.
 * Jmenovatel je značka `fails` s verdiktem `holds` nebo `fails`; `unsure` do něj nejde a hlásí se zvlášť.
 * Neposouzená položka nikdy není úspěch ani se nepočítá jako správný verdikt.
 */

/** Od kolika položek ve jmenovateli se výsledek nehlásí jako malý. Pod 30 hýbe jedna položka podílem o víc než 3 body. */
export const SMALL_DENOMINATOR = 30;

export type SolOutcome = 'holds' | 'fails' | 'unsure' | 'not_judged';

export type LabelledRow = Row & Pick<LabelledItem, 'claims' | 'human_label' | 'human_note'> & { outcome: SolOutcome };

export type OutcomeCounts = Record<SolOutcome, number>;

export type Share = { count: number; of: number; share: number | null };

export type Scope = {
  by_label: Record<HumanLabel, OutcomeCounts>;
  /** `share` je `null`, když jmenovatel je nula. */
  false_pass: Share & { small_denominator: boolean };
  /** Podíl `unsure` mezi posouzenými položkami dané značky. */
  unsure: Record<HumanLabel, Share>;
};

export type FalsePass = Pick<LabelledRow, 'id' | 'kind' | 'case' | 'claims' | 'human_note'> & { sol_reason: string };

export type FalsePassResult = { total: Scope; by_kind: Record<string, Scope>; false_passes: FalsePass[] };

/** Výsledek položky: stačí jedno `fails`; `holds` jen když platí všechna tvrzení; zbytek je `unsure`. */
function outcomeOf(row: Row): SolOutcome {
  if (row.status !== 'judged') {
    return 'not_judged';
  }
  if (row.sol_verdicts.some((verdict) => verdict.verdict === 'fails')) {
    return 'fails';
  }

  return passes(row.sol_verdicts) ? 'holds' : 'unsure';
}

/** Spojí značky člověka s verdikty Solu podle `id`; položky sady jsou unikátní (`readLabelledSet`). */
export function labelledRows(items: LabelledItem[], rows: Row[]): LabelledRow[] {
  const byId = new Map(items.map((item) => [item.id, item]));

  return rows.map((row) => {
    const { claims, human_label, human_note } = byId.get(row.id)!;

    return { ...row, claims, human_label, human_note, outcome: outcomeOf(row) };
  });
}

function share(count: number, of: number): Share {
  return { count, of, share: of === 0 ? null : count / of };
}

function outcomeCounts(rows: LabelledRow[]): OutcomeCounts {
  const counts: OutcomeCounts = { holds: 0, fails: 0, unsure: 0, not_judged: 0 };
  for (const row of rows) {
    counts[row.outcome] += 1;
  }

  return counts;
}

function scope(rows: LabelledRow[]): Scope {
  const by_label = Object.fromEntries(HUMAN_LABELS.map((label) => [label, outcomeCounts(rows.filter((row) => row.human_label === label))])) as Record<HumanLabel, OutcomeCounts>;
  const unsure = Object.fromEntries(
    HUMAN_LABELS.map((label) => {
      const counts = by_label[label];

      return [label, share(counts.unsure, counts.holds + counts.fails + counts.unsure)];
    }),
  ) as Record<HumanLabel, Share>;
  const { holds, fails } = by_label.fails;
  const denominator = holds + fails;

  return { by_label, false_pass: { ...share(holds, denominator), small_denominator: denominator < SMALL_DENOMINATOR }, unsure };
}

/** Důvod Solu z verdiktů. U věty `holds` schéma důvod nemá, proto může být prázdný. */
function reasonOf(row: LabelledRow): string {
  return redact(row.sol_verdicts.map((verdict) => verdict.reason).filter((reason) => reason !== '').join('; '));
}

export function falsePassResult(rows: LabelledRow[]): FalsePassResult {
  const kinds = [...new Set(rows.map((row) => row.kind))].sort();

  return {
    total: scope(rows),
    by_kind: Object.fromEntries(kinds.map((kind) => [kind, scope(rows.filter((row) => row.kind === kind))])),
    false_passes: rows
      .filter((row) => row.human_label === 'fails' && row.outcome === 'holds')
      .map((row) => ({ id: row.id, kind: row.kind, case: row.case, claims: row.claims, human_note: row.human_note, sol_reason: reasonOf(row) })),
  };
}
