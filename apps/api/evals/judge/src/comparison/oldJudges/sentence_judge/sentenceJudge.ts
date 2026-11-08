import { changeSentence } from '../../../kinds/change_sentence/changeSentence.ts';
import { record } from '../../../record.ts';
import { isVerdict, type ClaimVerdict } from '../../../verdicts.ts';
import { firstMessageText, parsedJson, type OldJudge } from '../OldJudge.ts';

/** Předpona poslední zprávy `SentenceJudge`, strojový formát našeho kódu. */
const SENTENCE_PREFIX = 'Věta: ';

/** `SentenceJudge`: všechna tvrzení o větě jedním voláním a k tomu `naturalness`. */
export const sentenceJudge: OldJudge = {
  name: 'SentenceJudge',
  kind: changeSentence,
  read(verdict) {
    const { claims, naturalness } = record(verdict);
    if (!Array.isArray(claims) || claims.length === 0) {
      return null;
    }
    const verdicts: ClaimVerdict[] = [];
    for (const { claim, verdict: value, reason } of claims.map(record)) {
      if (typeof claim !== 'string' || !isVerdict(value)) {
        return null;
      }
      verdicts.push({ claim, verdict: value, reason: typeof reason === 'string' ? reason : '' });
    }

    return { verdicts, naturalness: typeof naturalness === 'number' ? naturalness : null };
  },
  answer: ({ text }) => text,
  request(request) {
    const prefix: unknown[] = Array.isArray(request.stable_prefix) ? request.stable_prefix : [];
    const context = record(parsedJson(String(record(prefix[1]).text ?? '')));
    const message = firstMessageText(request) ?? '';
    const sentence = message.startsWith(SENTENCE_PREFIX) ? parsedJson(message.slice(SENTENCE_PREFIX.length)) : null;
    if (!Array.isArray(context.claims) || typeof sentence !== 'string') {
      return null;
    }

    return {
      instructions: String(record(prefix[0]).text ?? '').trim(),
      claims: context.claims.map((claim) => String(record(claim).text)),
      text: [sentence],
      context: context.sentence_data,
    };
  },
};
