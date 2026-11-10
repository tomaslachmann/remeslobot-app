import type { ApiClient } from '@remeslobot/contracts';
import type { QueryKey } from '@tanstack/react-query';
import { answer } from '@/api/answer';
import { useServices } from '@/services/ServicesContext';
import { useDrawerRead, type DrawerRead } from '../../source/useDrawerRead';

/** Odpověď klienta API na čtení celého záznamu (`api.GET` z kontraktu). */
type Answered<T> = Promise<{ data?: T; error?: unknown; response?: Response }>;

/**
 * Celý záznam ze šuplíku firmy `companyId` (detail zakázky, detail člověka), čtený jako všechno ze
 * šuplíku (`useDrawerRead`) pod klíčem `tail`. Každý druh má vlastní cestu a tvar v kontraktu,
 * proto čtení `request` dodá detail; odmítnutí i výpadek sítě řekne stav čtení.
 */
export function useRecordDetail<T>(companyId: string, tail: QueryKey, request: (api: ApiClient) => Answered<T>): DrawerRead<T> {
  const { api } = useServices();

  return useDrawerRead(companyId, tail, () => answer(request(api)));
}
