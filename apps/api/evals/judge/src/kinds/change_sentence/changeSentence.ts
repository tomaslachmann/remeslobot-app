import { isRecord, record } from '../../record.ts';
import { isVerdict, passes, summarize, type ClaimVerdict } from '../../verdicts.ts';
import { readInstructions, strictObject, type JudgeKind } from '../JudgeKind.ts';

/**
 * Věta o změnách: stejné zprávy jako `SentenceJudge::verdicts()` (instrukce, prefix
 * `{claims, sentence_data}`, pak „Věta: …“), schéma `SentenceJudge::schema()`.
 */
export const changeSentence: JudgeKind = {
  name: 'change_sentence',
  schema: {
    name: 'change_sentence_verdicts',
    schema: strictObject({
      holds: { type: 'array', items: { type: 'integer' } },
      others: { type: 'array', items: strictObject({ claim: { type: 'integer' }, reason: { type: 'string' }, verdict: { type: 'string', enum: ['fails', 'unsure'] } }) },
      naturalness: { type: 'integer' },
    }),
  },
  rubricPrompt: JSON.stringify([
    { role: 'system', content: '{{ instructions }}' },
    { role: 'system', content: '{{ judge_context }}' },
    { role: 'user', content: '{{ judge_input }}' },
  ]),
  instructions: () => readInstructions('app/Domain/Evals/Kinds/Turn/Outcome/ChangeSentence/judge.md'),
  vars: (item) => ({
    judge_context: JSON.stringify({ claims: item.claims.map((text, claim) => ({ claim, text })), sentence_data: item.context }),
    judge_input: `Věta: ${JSON.stringify(item.text[0] ?? '')}`,
  }),
  /** Jako `SentenceJudge::read()`: tvrzení, ke kterému se soudce nevyjádřil, je `unsure`, ne splněné. */
  read(claims, answer) {
    if (!isRecord(answer) || !Array.isArray(answer.holds) || !Array.isArray(answer.others)) {
      return null;
    }
    const holds: unknown[] = answer.holds;
    const others = new Map(answer.others.filter(isRecord).map((other) => [other.claim, other]));
    const verdicts = claims.map((claim, index): ClaimVerdict => {
      const other = others.get(index);
      if (other !== undefined) {
        return { claim, verdict: isVerdict(other.verdict) ? other.verdict : 'unsure', reason: typeof other.reason === 'string' ? other.reason : '' };
      }

      return holds.includes(index) ? { claim, verdict: 'holds', reason: '' } : { claim, verdict: 'unsure', reason: 'soudce se k tvrzení nevyjádřil' };
    });

    return summarize(verdicts, typeof answer.naturalness === 'number' ? answer.naturalness : null);
  },
  currentPass(verdict) {
    const { claims } = record(verdict);

    return Array.isArray(claims) ? passes(claims.map(record)) : null;
  },
};
