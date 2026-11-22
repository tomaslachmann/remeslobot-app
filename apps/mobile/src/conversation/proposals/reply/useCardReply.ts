import { useCallback, useState } from 'react';
import type { CardReplyPin } from '@/conversation/proposals/conversationProposals';
import { writtenChoice, type OpenProposal } from '@/conversation/proposals/proposalModule';
import type { ProposalCards } from '@/conversation/proposals/useProposals';

/**
 * Připnutí karty k liště rozhovoru (návrh 7j „ťukni a řekni“, #1084): ťuknutím na kartu řemeslník
 * řekne, o čem mluví, a co pak napíše, odejde jako odpověď vlastními slovy na tu kartu (`free_text_field`
 * z výpisu), ne jako zpráva Báře. Co slova znamenají, pozná server; aplikace text nerozebírá (ADR 0041).
 * Připnutá je nanejvýš jedna karta: ťuknutí na jinou připne tu, ťuknutí na tutéž ji pustí. Karta, která
 * se vyřídila nebo ze seznamu zmizela, připnutá není, a text pak zase patří rozhovoru. Nic nečeká ve
 * frontě: neodeslaný text zůstane v liště (ADR 0043).
 */
export function useCardReply(proposals: readonly OpenProposal[], cards: ProposalCards) {
  const [attachedId, setAttachedId] = useState<string | null>(null);
  const attached = proposals.find(({ id, free_text_field: field }) => id === attachedId && field !== null && cards.stateOf(id).outcome === null) ?? null;
  const field = attached?.free_text_field ?? null;

  return {
    /** Je k liště připnutá karta, která ještě čeká? */
    attached: attached !== null,
    /** Připnutí pro kartu návrhu: jestli je připnutá a co udělá ťuknutí. */
    pinOf: (proposal: OpenProposal): CardReplyPin => ({
      attached: proposal.id === attached?.id,
      onToggle: () => setAttachedId((current) => (current === proposal.id ? null : proposal.id)),
    }),
    detach: useCallback(() => setAttachedId(null), []),
    /** Pošle text jako odpověď na připnutou kartu; `null`, když žádná připnutá není. */
    send: attached === null || field === null ? null : (text: string) => cards.answer(attached, writtenChoice(field, text)),
  };
}
