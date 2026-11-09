import type { QueryClient, QueryKey } from '@tanstack/react-query';
import { useCallback } from 'react';
import type { Days } from '@/conversation/catchUp/useCatchUp';
import type { ConversationDay, ConversationSource } from '@/conversation/conversationSource';

export type SupersededProposal = ConversationDay['superseded_proposals'][number];

/**
 * Nahrazené otázky dneška přímo ze serveru. Nahrazení nepřidá záznam, takže se den po něm sám
 * neobnoví. Do cache jde jen tohle pole: celý snímek dne by přepsal záznamy dočtené mezitím
 * (`useCatchUp`) a znovunačtení všech stránek by nic nepřineslo. Neúspěch vyhodí `Rejection`.
 */
export function useSupersededToday(client: QueryClient, key: QueryKey, source: Pick<ConversationSource, 'day'>) {
  return useCallback(async (): Promise<readonly SupersededProposal[]> => {
    const day = await source.day(null);
    client.setQueryData<Days>(key, (data) =>
      data ? { ...data, pages: data.pages.map((page) => (page.date === day.date ? { ...page, superseded_proposals: day.superseded_proposals } : page)) } : data,
    );

    return day.superseded_proposals;
  }, [client, key, source]);
}
