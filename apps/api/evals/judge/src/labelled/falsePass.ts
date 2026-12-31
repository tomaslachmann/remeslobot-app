import { redact } from '../redact.ts';
import type { Row } from '../summary.ts';
import { passes } from '../verdicts.ts';
import { HUMAN_LABELS, type HumanLabel, type LabelledItem } from './labelledSet.ts';

/**
 * False-pass rate soudce nad ručními značkami (#567): kolikrát soudce pustil špatnou odpověď jako správnou.
 * Jmenovatel je značka `fails` s verdiktem `holds` nebo `fails`; `unsure` do něj nejde a hlásí se zvlášť.
 * Neposouzená položka nikdy není úspěch ani se nepočítá jako správný verdikt.
 */

/** Od kolika položek ve jmenovateli se výsledek nehlásí jako malý. Jen upozornění, ne statistický test ani rozhodnutí zakladatele. */
export const SMALL_DENOMINATOR = 30;

export type SolOutcome = 'holds' | 'fails' | 'unsure' | 'not_judged';

export type LabelledRow = Row & Pick<LabelledItem, 'claims' | 'text' | 'human_label' | 'claim_labels' | 'human_note'> & { outcome: SolOutcome; not_delivered_to_customer: boolean; label_proposed_by_agent: boolean };

export type OutcomeCounts = Record<SolOutcome, number>;

/** `share` je `null`, když je jmenovatel nula nebo chybí verdikty: neposouzené položky nejsou náhodný vzorek, je to konec běhu. */
export type Share = { count: number; of: number; not_judged: number; share: number | null };

/** Položka je dvojice odpověď + tvrzení, proto položky téže odpovědi nejsou nezávislé pokusy. */
export type Answers = { items: number; answers: number };

export type Scope = {
  by_label: Record<HumanLabel, OutcomeCounts>;
  false_pass: Share & { small_denominator: boolean };
  /** Podíl `unsure` mezi posouzenými položkami dané značky. */
  unsure: Record<HumanLabel, Share>;
  /** Kolik různých odpovědí je za položkami celkem a za značkou `fails`. */
  answers: Answers & { fails: Answers };
};

export type FalsePass = Pick<LabelledRow, 'id' | 'kind' | 'case' | 'claims' | 'human_note'> & { sol_reason: string; not_delivered_to_customer?: true };

/** `not_delivered_to_customer` je podmnožina `total`: kolik výsledku stojí na odpovědích, které zákazník nedostal. */
export type FalsePassResult = { total: Scope; by_kind: Record<string, Scope>; not_delivered_to_customer: Scope; false_passes: FalsePass[] };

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

/** Verdikt, který nepokrývá všechna tvrzení položky, není verdikt položky: zbytek tvrzení soudce neviděl. */
function coveringClaims(row: Row, claims: string[]): Row {
  if (row.status !== 'judged' || row.sol_verdicts.length === claims.length) {
    return row;
  }

  return { ...row, status: 'not_judged', sol_pass: null, sol_reason: `Soudce posoudil ${row.sol_verdicts.length} z ${claims.length} tvrzení položky` };
}

/** Spojí značky člověka s verdikty soudce podle `id`; položky sady jsou unikátní (`readLabelledSet`). */
export function labelledRows(items: LabelledItem[], rows: Row[]): LabelledRow[] {
  const byId = new Map(items.map((item) => [item.id, item]));

  return rows.map((row) => {
    const { claims, text, human_label, claim_labels, human_note, not_delivered_to_customer, label_proposed_by_agent } = byId.get(row.id)!;
    const covered = coveringClaims(row, claims);

    return { ...covered, claims, text, human_label, ...(claim_labels !== undefined && { claim_labels }), human_note, outcome: outcomeOf(covered), not_delivered_to_customer: not_delivered_to_customer === true, label_proposed_by_agent: label_proposed_by_agent === true };
  });
}

function share(count: number, of: number, not_judged: number): Share {
  return { count, of, not_judged, share: of === 0 || not_judged > 0 ? null : count / of };
}

/** Různé odpovědi podle přesné shody textu; strukturované porovnání, ne porozumění jazyku. */
export function answersOf(rows: readonly { text: string[] }[]): Answers {
  return { items: rows.length, answers: new Set(rows.map((row) => JSON.stringify(row.text))).size };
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

      return [label, share(counts.unsure, counts.holds + counts.fails + counts.unsure, counts.not_judged)];
    }),
  ) as Record<HumanLabel, Share>;
  const { holds, fails, not_judged } = by_label.fails;
  const denominator = holds + fails;

  return {
    by_label,
    false_pass: { ...share(holds, denominator, not_judged), small_denominator: denominator < SMALL_DENOMINATOR },
    unsure,
    answers: { ...answersOf(rows), fails: answersOf(rows.filter((row) => row.human_label === 'fails')) },
  };
}

/** Důvod soudce z verdiktů. U věty `holds` schéma důvod nemá, proto může být prázdný. */
function reasonOf(row: LabelledRow): string {
  return redact(row.sol_verdicts.map((verdict) => verdict.reason).filter((reason) => reason !== '').join('; '));
}

/** Rozsah pro každou hodnotu pole, podle abecedy. */
function scopesBy(field: 'kind' | 'case', rows: LabelledRow[]): Record<string, Scope> {
  const values = [...new Set(rows.map((row) => row[field]))].sort();

  return Object.fromEntries(values.map((value) => [value, scope(rows.filter((row) => row[field] === value))]));
}

export function falsePassResult(rows: LabelledRow[]): FalsePassResult {
  return {
    total: scope(rows),
    by_kind: scopesBy('kind', rows),
    not_delivered_to_customer: scope(rows.filter((row) => row.not_delivered_to_customer)),
    false_passes: rows
      .filter((row) => row.human_label === 'fails' && row.outcome === 'holds')
      .map((row) => ({ id: row.id, kind: row.kind, case: row.case, claims: row.claims, human_note: row.human_note, sol_reason: reasonOf(row), ...(row.not_delivered_to_customer ? { not_delivered_to_customer: true as const } : {}) })),
  };
}

/** Výsledek jednoho tvrzení. `by_case` ukáže, jestli chyby nejsou jen opakování jednoho případu. */
export type ClaimResult = FalsePassResult & { by_case: Record<string, Scope> };

/** Řádek položky zúžený na jedno tvrzení: jeho značka, jeho verdikt a jeho důvod. */
function claimRows(row: LabelledRow): LabelledRow[] {
  return (row.claim_labels ?? []).map((human_label, claim) => {
    const only = { ...row, claims: [row.claims[claim]!], human_label, sol_verdicts: row.sol_verdicts.slice(claim, claim + 1) };

    return { ...only, outcome: outcomeOf(only) };
  });
}

/** Klíč je tvrzení; `null` u sady s jednou značkou na položku. Tvrzení jsou různé otázky, do jednoho podílu se nesčítají. */
export function claimResults(rows: LabelledRow[]): Record<string, ClaimResult> | null {
  const split = rows.flatMap(claimRows);
  const claims = [...new Set(split.map((row) => row.claims[0]!))];
  const resultOf = (own: LabelledRow[]): ClaimResult => ({ ...falsePassResult(own), by_case: scopesBy('case', own) });

  return claims.length === 0 ? null : Object.fromEntries(claims.map((claim) => [claim, resultOf(split.filter((row) => row.claims[0] === claim))]));
}
