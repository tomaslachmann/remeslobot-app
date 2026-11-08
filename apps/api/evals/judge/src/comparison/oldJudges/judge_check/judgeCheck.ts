import { conversation } from '../../../kinds/conversation/conversation.ts';
import { record } from '../../../record.ts';
import { isVerdict } from '../../../verdicts.ts';
import { firstMessageText, parsedJson, type OldJudge } from '../OldJudge.ts';

/** Co v rozhovoru řekl asistent. Položka sady má v `text` někdy jen poslední odpověď, soudce čte celý rozhovor. */
const assistantSaid = (conversation: unknown): string[] => (Array.isArray(conversation) ? conversation : []).map(record).filter((entry) => entry.from === 'assistant').map((entry) => String(entry.body));

/** `JudgeCheck`: jedno tvrzení na volání, model z konfigurace běhu. */
export const judgeCheck: OldJudge = {
  name: 'JudgeCheck',
  kind: conversation,
  read(verdict, claims) {
    const { verdict: value, reason } = record(verdict);
    if (!isVerdict(value)) {
      return null;
    }

    return { verdicts: [{ claim: claims[0] ?? '', verdict: value, reason: typeof reason === 'string' ? reason : '' }], naturalness: null };
  },
  answer: ({ context }) => assistantSaid(record(context).conversation),
  /** Starší volání nesla i `change_sentence` a soudila větu, ne rozhovor; ta se se sadou nepárují. */
  request(request) {
    const data = record(parsedJson(firstMessageText(request) ?? ''));
    if (Object.keys(data).sort().join() !== 'claim,conversation' || typeof data.claim !== 'string' || !Array.isArray(data.conversation)) {
      return null;
    }

    return { instructions: String(request.system ?? '').trim(), claims: [data.claim], text: assistantSaid(data.conversation), context: { conversation: data.conversation } };
  },
};
