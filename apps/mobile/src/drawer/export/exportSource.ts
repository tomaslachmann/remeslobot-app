import type { ApiClient, components } from '@remeslobot/contracts';
import { answer } from '@/api/answer';
import type { RequestKey } from '@/api/idempotency/RequestKey';

export type CompanyExport = components['schemas']['CompanyExportResource'];
export type LatestExport = { latest: CompanyExport | null };

/** Export dat firmy z API (#71). Neúspěch vyhodí `Rejection` (výpadek sítě je `networkFailure`). */
export function apiExportSource(api: ApiClient, companyId: string) {
  const path = { company: companyId };

  return {
    /** Poslední export firmy, nebo `null`, když žádný nebyl. */
    latest: (): Promise<LatestExport> => answer(api.GET('/companies/{company}/exports', { params: { path } })),
    /** Spustí export; když už se jeden připravuje, server vrátí ten a druhý nezaloží. */
    start: (key: RequestKey): Promise<CompanyExport> => answer(api.POST('/companies/{company}/exports', { params: { path, header: key.headers() } })),
  };
}
