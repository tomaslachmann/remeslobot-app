import { useCallback, useState } from 'react';
import type { CardReplyAttachment } from '@/conversation/proposals/conversationProposals';
import { writtenChoice, type OpenProposal } from '@/conversation/proposals/proposalModule';
import type { ProposalCards } from '@/conversation/proposals/useProposals';

/**
 * Karta, ke které se odpovídá (návrh 7j „ťukni a řekni“, #1084): ťuknutím na kartu řemeslník
 * řekne, o čem mluví, a co pak napíše, odejde jako odpověď vlastními slovy na tu kartu (`free_text_field`
 * z výpisu), ne jako zpráva Báře. Co slova znamenají, pozná server; aplikace text nerozebírá (ADR 0041).
 * K odpovědi je připojená nanejvýš jedna karta: ťuknutí na jinou připojí tu, ťuknutí na tutéž ji pustí.
 * Karta, která se vyřídila nebo ze seznamu zmizela, připojená není, a text pak zase patří rozhovoru.
 * Nic nečeká ve frontě: neodeslaný text zůstane v liště (ADR 0043). Není to připnutí nahoře v rozhovoru
 * (#650, `usePinnedCard`). Odpověď na kartu fotku nést neumí (#325): dokud je k liště přiložená (`photoAttached`),
 * kartu připojit nejde a `refused` řekne, že o to řemeslník stál.
 */
export function useCardReply(proposals: readonly OpenProposal[], cards: ProposalCards, photoAttached = false) {
  const [attachedId, setAttachedId] = useState<string | null>(null);
  const [refused, setRefused] = useState(false);
  if (refused && !photoAttached) setRefused(false);
  const attached = photoAttached ? null : (proposals.find(({ id, free_text_field: field }) => id === attachedId && field !== null && cards.stateOf(id).outcome === null) ?? null);
  const field = attached?.free_text_field ?? null;

  return {
    /** Je k liště připojená karta, která ještě čeká? */
    attached: attached !== null,
    /** Odpověď na připojenou kartu odchází: pustit ji teď nejde, jinak by opakování odešlo jako zpráva. */
    busy: attached !== null && cards.stateOf(attached.id).busy !== null,
    /** Připojení pro kartu návrhu: jestli je připojená a co udělá ťuknutí. */
    attachmentOf: (proposal: OpenProposal): CardReplyAttachment => ({
      attached: proposal.id === attached?.id,
      onToggle: () => (photoAttached ? setRefused(true) : setAttachedId((current) => (current === proposal.id ? null : proposal.id))),
    }),
    /** Ťuknutí na kartu nic nepřipojilo, protože je přiložená fotka. */
    refused,
    detach: useCallback(() => setAttachedId(null), []),
    /** Pošle text jako odpověď na připojenou kartu; `null`, když žádná připojená není. */
    send: attached === null || field === null ? null : (text: string) => cards.answer(attached, writtenChoice(field, text)),
  };
}
