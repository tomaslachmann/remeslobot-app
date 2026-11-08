/**
 * Verdikt soudce Sol v dnešním tvaru (ADR 0045, #566) a jeho převod na tvar `llm-rubric`.
 * Úspěch je jen `holds`; `fails`, `unsure` i odpověď, kterou nejde přečíst, neprojdou.
 * Promptfoo z odpovědi soudce bere jen `pass`, `score` a `reason`, proto verdikty nese `metadata`.
 */

export const VERDICTS = ['holds', 'fails', 'unsure'] as const;

export type Verdict = (typeof VERDICTS)[number];

export type ClaimVerdict = { claim: string; verdict: Verdict; reason: string };

export type Judged = { pass: boolean; score: number; reason: string; verdicts: ClaimVerdict[]; naturalness: number | null };

export function isVerdict(value: unknown): value is Verdict {
  return (VERDICTS as readonly unknown[]).includes(value);
}

/** Jediné pravidlo úspěchu: aspoň jedno tvrzení a všechna `holds`. */
export function passes(verdicts: readonly { verdict?: unknown }[]): boolean {
  return verdicts.length > 0 && verdicts.every((v) => v.verdict === 'holds');
}

/** `sol_reason` v `sol-verdicts.json`: jen nesplněná tvrzení, jinak `holds`. */
export function failureReason(verdicts: readonly ClaimVerdict[]): string {
  const others = verdicts.filter((v) => v.verdict !== 'holds').map((v) => `${v.verdict}: ${v.claim} (${v.reason})`);

  return others.length === 0 ? 'holds' : others.join('; ');
}

/** Důvod pro rozhraní promptfoo: každé tvrzení s důvodem Solu, i u splněného (#717). */
function claimsReason(verdicts: readonly ClaimVerdict[]): string {
  return verdicts.map((v) => `${v.verdict}: ${v.claim}${v.reason === '' ? '' : ` (${v.reason})`}`).join('; ');
}

export function summarize(verdicts: ClaimVerdict[], naturalness: number | null): Judged {
  const pass = passes(verdicts);

  return { pass, score: pass ? 1 : 0, reason: claimsReason(verdicts), verdicts, naturalness };
}
