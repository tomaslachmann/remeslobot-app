import { isRecord } from '../../record.ts';
import { isVerdict, summarize, type ClaimVerdict } from '../../verdicts.ts';
import { evidenceField, readInstructions, strictObject, type JudgeKind } from '../JudgeKind.ts';

/**
 * Věta o změnách: zprávy jsou instrukce, prefix `{claims, sentence_data}`, pak „Věta: …“.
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
    judge_context: JSON.stringify({ claims: item.claims.map((text, claim) => ({ claim, text })), sentence_data: item.context, ...evidenceField(item, 'sentence_data', item.context) }),
    judge_input: `Věta: ${JSON.stringify(item.text[0] ?? '')}`,
  }),
  /**
   * Každé tvrzení musí být v `holds` nebo v `others`. Tvrzení, ke kterému se soudce nevyjádřil, není verdikt `unsure`
   * (ten je vyjádření „z dat to nepoznám“), ale odpověď, která nejde přečíst: položka je „neposouzeno“ (#1097).
   */
  read(claims, answer) {
    if (!isRecord(answer) || !Array.isArray(answer.holds) || !Array.isArray(answer.others)) {
      return null;
    }
    const holds: unknown[] = answer.holds;
    const others = new Map(answer.others.filter(isRecord).map((other) => [other.claim, other]));
    if (!claims.every((_claim, index) => others.has(index) || holds.includes(index))) {
      return null;
    }
    const verdicts = claims.map((claim, index): ClaimVerdict => {
      const other = others.get(index);
      if (other !== undefined) {
        return { claim, verdict: isVerdict(other.verdict) ? other.verdict : 'unsure', reason: typeof other.reason === 'string' ? other.reason : '' };
      }

      return { claim, verdict: 'holds', reason: '' };
    });

    return summarize(verdicts, typeof answer.naturalness === 'number' ? answer.naturalness : null);
  },
};
