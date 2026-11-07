import { isRecord, record } from '../../record.ts';
import { VERDICTS, isVerdict, summarize } from '../../verdicts.ts';
import { readInstructions, strictObject, type JudgeKind } from '../JudgeKind.ts';

/**
 * Rozhovor: stejné zprávy jako `StructuredAsk::ask()` (instrukce, pak JSON `{claim, conversation}`),
 * schéma `JudgeCheck::schema()` a jedno tvrzení na položku.
 */
export const conversation: JudgeKind = {
  name: 'conversation',
  schema: {
    name: 'judge_verdict',
    schema: strictObject({ verdict: { type: 'string', enum: [...VERDICTS] }, reason: { type: 'string' } }),
  },
  rubricPrompt: JSON.stringify([
    { role: 'system', content: '{{ instructions }}' },
    { role: 'user', content: '{{ judge_input }}' },
  ]),
  instructions: () => readInstructions('app/Domain/Evals/Kinds/Turn/Outcome/Judge/judge.md'),
  vars: (item) => ({
    judge_input: JSON.stringify({ claim: item.claims[0], conversation: record(item.context).conversation ?? [] }, null, 4),
  }),
  read(claims, answer) {
    if (!isRecord(answer) || !isVerdict(answer.verdict)) {
      return null;
    }

    return summarize([{ claim: claims[0] ?? '', verdict: answer.verdict, reason: typeof answer.reason === 'string' ? answer.reason : '' }], null);
  },
  currentPass(verdict) {
    const { verdict: current } = record(verdict);

    return typeof current === 'string' ? current === 'holds' : null;
  },
};
