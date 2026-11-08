import { isRecord, record } from '../../record.ts';
import { VERDICTS, isVerdict, summarize } from '../../verdicts.ts';
import { evidenceField, readInstructions, strictObject, type JudgeKind } from '../JudgeKind.ts';

/**
 * Rozhovor: zprávy jsou instrukce, pak JSON `{claim, conversation}`,
 * a jedno tvrzení na položku.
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
  vars: (item) => {
    const conversation = record(item.context).conversation ?? [];
    const evidence = evidenceField(item, 'conversation', conversation);

    // Důkazy jsou desítky tisíc znaků a odsazení by je prodražilo o polovinu; bez nich zůstává prompt beze změny.
    return { judge_input: JSON.stringify({ claim: item.claims[0], conversation, ...evidence }, null, evidence.evidence ? undefined : 4) };
  },
  read(claims, answer) {
    if (!isRecord(answer) || !isVerdict(answer.verdict)) {
      return null;
    }

    return summarize([{ claim: claims[0] ?? '', verdict: answer.verdict, reason: typeof answer.reason === 'string' ? answer.reason : '' }], null);
  },
};
