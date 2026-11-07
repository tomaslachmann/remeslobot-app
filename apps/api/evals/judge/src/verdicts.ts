/**
 * Verdikt soudce Sol v dnešním tvaru (ADR 0045, #566) a jeho převod na tvar `llm-rubric`.
 * Úspěch je jen `holds`; `fails`, `unsure` i odpověď, kterou nejde přečíst, neprojdou.
 * Promptfoo z odpovědi soudce bere jen `pass`, `score` a `reason`, proto verdikty nese `metadata`.
 */

export type Verdict = 'holds' | 'fails' | 'unsure';

export type ClaimVerdict = { claim: string; verdict: Verdict; reason: string };

export type Judged = { pass: boolean; score: number; reason: string; verdicts: ClaimVerdict[]; naturalness: number | null };

const VERDICTS: readonly string[] = ['holds', 'fails', 'unsure'];

function isRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === 'object' && value !== null && !Array.isArray(value);
}

function summarize(verdicts: ClaimVerdict[], naturalness: number | null): Judged {
  const pass = verdicts.length > 0 && verdicts.every((v) => v.verdict === 'holds');
  const others = verdicts.filter((v) => v.verdict !== 'holds').map((v) => `${v.verdict}: ${v.claim} (${v.reason})`);

  return { pass, score: pass ? 1 : 0, reason: others.length === 0 ? 'holds' : others.join('; '), verdicts, naturalness };
}

/** Soudce rozhovoru: jedno tvrzení, `{verdict, reason}` jako `JudgeCheck`. `null` = odpověď nejde přečíst. */
export function readConversation(claim: string, answer: unknown): Judged | null {
  if (!isRecord(answer) || typeof answer.verdict !== 'string' || !VERDICTS.includes(answer.verdict)) {
    return null;
  }

  return summarize([{ claim, verdict: answer.verdict as Verdict, reason: typeof answer.reason === 'string' ? answer.reason : '' }], null);
}

/**
 * Soudce věty: `{holds, others, naturalness}` jako `SentenceJudge::read()`. Tvrzení, ke kterému
 * se soudce nevyjádřil, je `unsure`, ne splněné. `null` = odpověď nejde přečíst.
 */
export function readSentence(claims: string[], answer: unknown): Judged | null {
  if (!isRecord(answer) || !Array.isArray(answer.holds) || !Array.isArray(answer.others)) {
    return null;
  }
  const others = new Map<number, Record<string, unknown>>();
  for (const other of answer.others) {
    if (isRecord(other) && typeof other.claim === 'number') {
      others.set(other.claim, other);
    }
  }
  const verdicts = claims.map((claim, index): ClaimVerdict => {
    const other = others.get(index);
    if (other !== undefined) {
      const verdict = typeof other.verdict === 'string' && VERDICTS.includes(other.verdict) ? (other.verdict as Verdict) : 'unsure';

      return { claim, verdict, reason: typeof other.reason === 'string' ? other.reason : '' };
    }

    return (answer.holds as unknown[]).includes(index)
      ? { claim, verdict: 'holds', reason: '' }
      : { claim, verdict: 'unsure', reason: 'soudce se k tvrzení nevyjádřil' };
  });

  return summarize(verdicts, typeof answer.naturalness === 'number' ? answer.naturalness : null);
}
