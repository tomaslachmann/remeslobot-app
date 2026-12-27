import type { CallerUtterance, SpokenReply } from './transcript.ts';

export const END_REASONS = ['caller_hung_up', 'assistant_hung_up', 'transferred', 'connection_lost'] as const;

export const FALLBACK_CAUSES = ['brain', 'judge', 'backend', 'speech'] as const;

export type RoleSpend = { input_tokens: number; output_tokens: number; cost_microusd: number };

/** `POST /internal/phone/calls/{call_id}/end` (`phone/end-call.json`), odpověď 204. */
export type EndCallRequest = {
  reason: (typeof END_REASONS)[number];
  /** Od zvednutí do zavěšení nebo přepojení. */
  duration_ms: number;
  /** Poslední přidělené `seq`, i vynechané nebo nedoručené; 0 = žádné se nepřidělilo. */
  last_seq: number;
  /** Přidělená `seq` bez záznamu (promluva bez přepisu). */
  skipped_seqs: number[];
  undelivered: { utterances: CallerUtterance[]; replies: SpokenReply[] };
  spend: { brain: RoleSpend; judge: RoleSpend; speech: RoleSpend };
  /** Záznam ze zálohy; stačí na vzkaz i bez úspěšného `/calls`. */
  fallback: { called_number: string; caller_number: string | null; started_at: string; cause: (typeof FALLBACK_CAUSES)[number] } | null;
};
