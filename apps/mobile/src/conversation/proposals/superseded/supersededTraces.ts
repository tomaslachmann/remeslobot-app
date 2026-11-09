import type { ConversationDay } from '@/conversation/conversationSource';
import type { RowBase } from '@/conversation/rows/conversationRows';
import type { Timed } from '@/conversation/rows/placeByTime';
import { silentRow } from '@/conversation/rows/silentRow';

/** Stopa „staženo, nahrazeno novější otázkou“ bez karty (CONTEXT: Nahrazení otázky). Položka dne nese jen ID, text je vždy stejný. */
export type SupersededTraceRow = RowBase & { readonly view: 'supersededTrace' };

/**
 * Stopy nahrazených otázek jednoho dne, každá v čase nahrazení. Otázka, která má v rozhovoru kartu
 * (`onCards`: čekající i složená do stopy na svém místě), druhou stopu nedostane.
 */
export const supersededTraces = (day: ConversationDay, onCards: ReadonlySet<string>): readonly Timed<SupersededTraceRow>[] =>
  day.superseded_proposals
    .filter(({ proposal_id: proposalId }) => !onCards.has(proposalId))
    .map(({ proposal_id: proposalId, superseded_at: supersededAt }) => ({
      createdAt: supersededAt,
      rows: [{ ...silentRow, key: `superseded-${proposalId}`, view: 'supersededTrace', turnId: null }],
    }));
