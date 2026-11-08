import type { ExportItem } from '../exportDocument.ts';
import { answersOf } from '../labelled/falsePass.ts';
import { type HumanLabel, type LabelledItem } from '../labelled/labelledSet.ts';
import { record } from '../record.ts';
import type { Row } from '../summary.ts';
import { currentPass } from '../summary.ts';
import type { ClaimVerdict, Verdict } from '../verdicts.ts';
import type { OldJudge, OldRead } from './oldJudges/OldJudge.ts';
import { OLD_JUDGES, oldJudgeOf } from './oldJudges/registry.ts';

/**
 * Srovnání verdiktů po tvrzeních nad jedním exportem (#568). Co nejde porovnat, je `not_compared`
 * s důvodem, nikdy shoda. Kdo měl pravdu, určí jen značka člověka u téhož textu a tvrzení; bez ní je
 * to neurčeno. Rozdíl sám o ničem nerozhoduje.
 */

export type ClaimRow = {
  item_id: string;
  case: string;
  judge: string;
  claim: string;
  text: string[];
  old: Verdict | null;
  old_reason: string;
  sol: Verdict | null;
  sol_reason: string;
  state: 'agree' | 'differ' | 'not_compared';
  /** Proč nejde porovnat. */
  why: string | null;
  /** Značka člověka; `null` = neurčeno. */
  label: HumanLabel | null;
  /** Byla značka dána nad stejnými daty pro soudce? `null` = značka není. */
  same_context: boolean | null;
};

export type Naturalness = { compared: number; missing: number; same: number; off_by_one: number; off_more: number; mean_old: number | null; mean_sol: number | null; mean_gap: number | null; answers: number };

export type JudgeResult = {
  judge: OldJudge;
  rows: ClaimRow[];
  /** `null` = tento soudce `naturalness` nedává. */
  naturalness: Naturalness | null;
};

type Label = { label: HumanLabel | null; context: string };

export type Labels = Map<string, Label>;

/** Stejný zápis pro stejná data bez ohledu na pořadí klíčů. */
export function canonical(value: unknown): string {
  return JSON.stringify(value, (_key, part: unknown) => {
    if (typeof part !== 'object' || part === null || Array.isArray(part)) {
      return part;
    }

    return Object.fromEntries(Object.entries(part).sort(([a], [b]) => (a < b ? -1 : 1)));
  });
}

/** Klíč značky: druh, tvrzení a text, který soudce posuzuje. */
function labelKey(item: { kind: string; text: string[]; context: unknown }, claim: string): string {
  return JSON.stringify([item.kind, claim, oldJudgeOf(item.kind)?.answer(item) ?? item.text]);
}

/** Značky podle druhu, tvrzení a přesného textu. Dvě různé značky téže dvojice jsou neurčeno. */
export function labelsOf(items: LabelledItem[]): Labels {
  const labels: Labels = new Map();
  for (const item of items) {
    for (const claim of item.claims) {
      const key = labelKey(item, claim);
      const known = labels.get(key);
      labels.set(key, { label: known === undefined || known.label === item.human_label ? item.human_label : null, context: canonical(item.context) });
    }
  }

  return labels;
}

export type ReadOld = (item: ExportItem, judge: OldJudge) => OldRead | null;

/** Starý verdikt z exportu; srovnání nad sadou ho bere z uložených verdiktů. */
export const fromExport: ReadOld = (item, judge) => judge.read(item.current_verdict, item.claims);

/** Verdikty musí být z tohoto exportu. Jiný běh má stejná `id`, proto i kontrola dnešního verdiktu. */
export function assertSameRun(items: ExportItem[], rows: Row[]): void {
  const byId = new Map(items.map((item) => [item.id, item]));
  for (const row of rows) {
    const item = byId.get(row.id);
    if (item === undefined) {
      throw new Error(`verdikty Solu nejsou z tohoto exportu: položka ${row.id} v něm není`);
    }
    if (row.current_pass !== null && row.current_pass !== currentPass(item)) {
      throw new Error(`verdikty Solu nejsou z tohoto exportu: položka ${row.id} má jiný dnešní verdikt`);
    }
  }
}

/** Co brání porovnat celou položku. */
function blockedBy(item: ExportItem, judge: OldJudge | undefined, row: Row | undefined, old: OldRead | null): string | null {
  if (judge === undefined) {
    return `druh ${item.kind} nemá starého soudce`;
  }
  if (item.status !== 'judged') {
    return `položka má stav ${item.status}`;
  }
  if (old === null) {
    return `${judge.name} nemá verdikt`;
  }
  if (row === undefined) {
    return 'Sol položku vůbec nemá';
  }

  return row.status === 'judged' ? null : `Sol neposoudil: ${row.sol_reason}`;
}

const sameClaim = (verdict: ClaimVerdict | undefined, claim: string) => verdict !== undefined && verdict.claim === claim;

export function compareClaims(items: ExportItem[], rows: Row[], labels: Labels, readOld: ReadOld = fromExport): ClaimRow[] {
  const byId = new Map(rows.map((row) => [row.id, row]));

  return items.flatMap((item) => {
    const judge = oldJudgeOf(item.kind);
    const row = byId.get(item.id);
    const old = judge === undefined || item.status !== 'judged' ? null : readOld(item, judge);
    const blocked = blockedBy(item, judge, row, old);
    // Položka bez tvrzení nesmí ze srovnání tiše zmizet.
    const claims = item.claims.length > 0 ? item.claims : ['(položka bez tvrzení)'];

    return claims.map((claim, index): ClaimRow => {
      const oldVerdict = old?.verdicts[index];
      const solVerdict = row?.sol_verdicts[index];
      const why = blocked ?? (!sameClaim(oldVerdict, claim) ? 'starý verdikt nepokrývá tvrzení' : !sameClaim(solVerdict, claim) ? 'verdikt Solu nepokrývá tvrzení' : null);
      const compared = why === null ? { old: oldVerdict!.verdict, sol: solVerdict!.verdict } : { old: null, sol: null };
      const label = labels.get(labelKey(item, claim));

      return {
        item_id: item.id,
        case: item.case,
        judge: judge?.name ?? item.kind,
        claim,
        text: item.text,
        ...compared,
        old_reason: oldVerdict?.reason ?? '',
        sol_reason: solVerdict?.reason ?? '',
        state: why !== null ? 'not_compared' : compared.old === compared.sol ? 'agree' : 'differ',
        why,
        label: label?.label ?? null,
        same_context: label === undefined || label.label === null ? null : label.context === canonical(item.context),
      };
    });
  });
}

const mean = (values: number[]) => (values.length === 0 ? null : values.reduce((sum, value) => sum + value, 0) / values.length);

/** `naturalness` není `holds`/`fails`: hlásí se po položkách, kolik se shoduje a o kolik se liší. `null` = soudce ji nedává. */
function naturalnessOf(items: ExportItem[], rows: Row[], judge: OldJudge, readOld: ReadOld): Naturalness | null {
  const byId = new Map(rows.map((row) => [row.id, row]));
  const judged = items.filter((item) => item.kind === judge.kind.name && item.status === 'judged');
  const scored = judged.map((item) => ({ item, old: readOld(item, judge)?.naturalness ?? null, sol: byId.get(item.id)?.naturalness ?? null }));
  if (!scored.some(({ old }) => old !== null)) {
    return null;
  }
  const both = scored.flatMap(({ item, old, sol }) => (old === null || sol === null ? [] : [{ item, old, sol, gap: Math.abs(old - sol) }]));

  return {
    compared: both.length,
    missing: scored.length - both.length,
    same: both.filter(({ gap }) => gap === 0).length,
    off_by_one: both.filter(({ gap }) => gap === 1).length,
    off_more: both.filter(({ gap }) => gap > 1).length,
    mean_old: mean(both.map(({ old }) => old)),
    mean_sol: mean(both.map(({ sol }) => sol)),
    mean_gap: mean(both.map(({ gap }) => gap)),
    answers: answersOf(both.map(({ item }) => item)).answers,
  };
}

/** Výsledek po starých soudcích zvlášť. Řádky bez známého soudce jsou v `orphans`. */
export function byJudge(items: ExportItem[], rows: Row[], claims: ClaimRow[], readOld: ReadOld = fromExport): { results: JudgeResult[]; orphans: ClaimRow[] } {
  const known = new Set(OLD_JUDGES.map((judge) => judge.name));

  return {
    results: OLD_JUDGES.map((judge) => ({ judge, rows: claims.filter((claim) => claim.judge === judge.name), naturalness: naturalnessOf(items, rows, judge, readOld) })),
    orphans: claims.filter((claim) => !known.has(claim.judge)),
  };
}

/** Kolik různých dvojic text + tvrzení dostalo od téhož soudce různý verdikt. */
export function unstablePairs(rows: ClaimRow[], verdict: (row: ClaimRow) => Verdict | null): number {
  const seen = new Map<string, Set<Verdict>>();
  for (const row of rows) {
    const value = verdict(row);
    if (row.state !== 'not_compared' && value !== null) {
      const key = JSON.stringify([row.claim, row.text]);
      seen.set(key, (seen.get(key) ?? new Set<Verdict>()).add(value));
    }
  }

  return [...seen.values()].filter((values) => values.size > 1).length;
}

/** Tvar `sol-verdicts.json` je náš; jiná hlavička znamená jiný soubor. */
export function judgeNameOf(file: unknown): string {
  const { judge } = record(file);
  if (typeof judge !== 'string' || judge === '') {
    throw new Error('verdikty Solu neříkají, který model soudil (`judge`)');
  }

  return judge;
}
