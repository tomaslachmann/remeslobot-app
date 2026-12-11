import type { QueryClient, QueryKey } from '@tanstack/react-query';
import { useCallback } from 'react';
import type { Days } from '@/conversation/catchUp/useCatchUp';
import type { ConversationDay, ConversationSource } from '@/conversation/conversationSource';

export type SupersededProposal = ConversationDay['superseded_proposals'][number];
export type DecidedProposal = ConversationDay['decided_proposals'][number];

/** Co o zmizelých kartách dneška ví server: které nahradila novější otázka a které vyřídil řemeslník sám (#1811). */
export type DayTraces = { readonly superseded: readonly SupersededProposal[]; readonly decided: readonly DecidedProposal[] };

/**
 * Nahrazené otázky a karty vyřízené dneška přímo ze serveru. Nahrazení nepřidá záznam, takže se den po něm sám
 * neobnoví. Do cache jdou jen tahle pole: celý snímek dne by přepsal záznamy dočtené mezitím
 * (`useCatchUp`) a znovunačtení všech stránek by nic nepřineslo. Neúspěch vyhodí `Rejection`.
 */
export function useSupersededToday(client: QueryClient, key: QueryKey, source: Pick<ConversationSource, 'day'>) {
  return useCallback(async (): Promise<DayTraces> => {
    const day = await source.day(null);
    client.setQueryData<Days>(key, (data) =>
      data ? { ...data, pages: data.pages.map((page) => (page.date === day.date ? { ...page, superseded_proposals: day.superseded_proposals, decided_proposals: day.decided_proposals } : page)) } : data,
    );

    return { superseded: day.superseded_proposals, decided: day.decided_proposals };
  }, [client, key, source]);
}
