import type { JudgeKind } from './JudgeKind.ts';
import { changeSentence } from './change_sentence/changeSentence.ts';
import { claimCheck } from './claim_check/claimCheck.ts';
import { conversation } from './conversation/conversation.ts';

const KINDS = new Map<unknown, JudgeKind>([conversation, changeSentence, claimCheck].map((kind) => [kind.name, kind]));

/** Druh položky podle názvu. `undefined` = neznámý druh; takovou položku soudce neposoudí. */
export function judgeKind(name: unknown): JudgeKind | undefined {
  return KINDS.get(name);
}
