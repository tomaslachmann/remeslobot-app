import type { OldJudge } from './OldJudge.ts';
import { judgeCheck } from './judge_check/judgeCheck.ts';
import { sentenceJudge } from './sentence_judge/sentenceJudge.ts';

export const OLD_JUDGES: readonly OldJudge[] = [judgeCheck, sentenceJudge];

/** Starý soudce položky podle jejího druhu. */
export function oldJudgeOf(kind: string): OldJudge | undefined {
  return OLD_JUDGES.find((judge) => judge.kind.name === kind);
}

/** Starý soudce uloženého volání podle jména schématu odpovědi. */
export function oldJudgeOfSchema(schema: unknown): OldJudge | undefined {
  return OLD_JUDGES.find((judge) => judge.kind.schema.name === schema);
}
