import { isRecord } from '../../record.ts';
import { VERDICTS, isVerdict, summarize } from '../../verdicts.ts';
import { readInstructions, strictObject, type JudgeKind } from '../JudgeKind.ts';

/** Bez uvozovek a s jednou mezerou: soudce je v citaci smí změnit, slova ne. */
const plain = (text: string) => text.replace(/["'„“”‚‘’«»]/g, '').replace(/\s+/g, ' ').trim();

const isQuoted = (excerpt: string, findings: string[]) => plain(excerpt) !== '' && findings.some((finding) => plain(finding).includes(plain(excerpt)));

/**
 * Nálezy kontroly odpovědi (#137): instrukce a JSON `{mistake, reply, findings}`, jedno tvrzení.
 * `holds` platí jen s doslovným úryvkem nálezu; bez něj verdikt není a položka je „neposouzeno“. Význam úryvku kód neposuzuje.
 */
export const claimCheck: JudgeKind = {
  name: 'claim_check',
  schema: {
    name: 'claim_check_verdict',
    schema: strictObject({ excerpt: { type: 'string' }, reason: { type: 'string' }, verdict: { type: 'string', enum: [...VERDICTS] } }),
  },
  rubricPrompt: JSON.stringify([
    { role: 'system', content: '{{ instructions }}' },
    { role: 'user', content: '{{ judge_input }}' },
  ]),
  instructions: () => readInstructions('app/Domain/Evals/Kinds/ClaimCheck/judge.md'),
  vars: (item) => ({ judge_input: JSON.stringify(item.context) }),
  read(claims, answer, vars) {
    if (!isRecord(answer) || !isVerdict(answer.verdict) || typeof answer.excerpt !== 'string' || typeof answer.reason !== 'string') {
      return null;
    }
    const { excerpt, reason, verdict } = answer;
    if (verdict === 'holds' && !isQuoted(excerpt, JSON.parse(String(vars.judge_input)).findings)) {
      return null;
    }

    return summarize([{ claim: claims[0] ?? '', verdict, reason: excerpt === '' ? reason : `${reason} Úryvek: „${excerpt}“` }], null);
  },
};
