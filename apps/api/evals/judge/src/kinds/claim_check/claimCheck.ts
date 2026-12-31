import { isRecord } from '../../record.ts';
import { VERDICTS, isVerdict, summarize, type ClaimVerdict } from '../../verdicts.ts';
import { readInstructions, strictObject, type JudgeKind } from '../JudgeKind.ts';

/** Otázky ve stejném pořadí jako tvrzení položky (`ClaimCheckJudgment::CLAIMS`). */
const QUESTIONS = ['identified', 'usable'] as const;

const verdict = strictObject({ reason: { type: 'string' }, verdict: { type: 'string', enum: [...VERDICTS] } });

/** Nálezy kontroly odpovědi (#137): instrukce a JSON `{mistake, findings, reply, …}`, obě tvrzení jedním posudkem. */
export const claimCheck: JudgeKind = {
  name: 'claim_check',
  schema: { name: 'claim_check_verdicts', schema: strictObject(Object.fromEntries(QUESTIONS.map((question) => [question, verdict]))) },
  rubricPrompt: JSON.stringify([
    { role: 'system', content: '{{ instructions }}' },
    { role: 'user', content: '{{ judge_input }}' },
  ]),
  instructions: () => readInstructions('app/Domain/Evals/Kinds/ClaimCheck/judge.md'),
  vars: (item) => ({ judge_input: JSON.stringify(item.context) }),
  read(claims, answer) {
    if (!isRecord(answer) || claims.length !== QUESTIONS.length) {
      return null;
    }
    const verdicts = QUESTIONS.flatMap((question, index): ClaimVerdict[] => {
      const given = answer[question];

      return isRecord(given) && isVerdict(given.verdict) ? [{ claim: claims[index]!, verdict: given.verdict, reason: typeof given.reason === 'string' ? given.reason : '' }] : [];
    });

    return verdicts.length === claims.length ? summarize(verdicts, null) : null;
  },
};
