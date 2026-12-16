import type { ApiClient } from '@remeslobot/contracts';
import { answer } from '@/api/answer';
import type { RequestKey } from '@/api/idempotency/RequestKey';

/**
 * Vydá odkaz do portálu k dokladu `recordId` firmy `companyId` (`POST /companies/{company}/portal-links`, #2047) a
 * vrátí jeho adresu. Odmítnutí serveru (`portal_link_expired`, `portal_link_unavailable`, 404) vyhodí jako `Rejection`.
 */
export async function issuePortalLink(api: ApiClient, companyId: string, recordId: string, key: RequestKey): Promise<string> {
  const { url } = await answer(api.POST('/companies/{company}/portal-links', { params: { path: { company: companyId }, header: key.headers() }, body: { record_id: recordId } }));

  return url;
}
