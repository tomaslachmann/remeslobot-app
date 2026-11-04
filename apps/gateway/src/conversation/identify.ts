// Kdo se k rozhovoru připojuje (#219): gateway se zeptá API přes kontrakt (`GET /me`).
// Neplatný token je 401, uživatel mimo firmu z adresy 403; nedostupné nebo pomalé API je chyba
// (volající ji promítne do 503), aby výpadek API nevypadal jako odhlášení.
import type { ApiClient } from '@remeslobot/contracts';

/** Jak dlouho gateway čeká na `GET /me`. */
export const IDENTIFY_TIMEOUT_MS = 5_000;

export type Identity = { user: string } | { refused: 401 | 403 };

export type Identify = (authorization: string, companyId: string) => Promise<Identity>;

/** Uživatel z `GET /me`, když je členem firmy `companyId`; jinak důvod odmítnutí. */
export function identifyWith(api: ApiClient, timeoutMs = IDENTIFY_TIMEOUT_MS): Identify {
  return async (authorization, companyId) => {
    const { data, response } = await api.GET('/me', {
      headers: { Authorization: authorization },
      signal: AbortSignal.timeout(timeoutMs),
    });
    if (response.status === 401) return { refused: 401 };
    if (data === undefined) throw new Error(`GET /me skončilo stavem ${response.status}`);
    const member = data.companies.some((company) => company.id.toLowerCase() === companyId.toLowerCase());

    return member ? { user: data.id.toLowerCase() } : { refused: 403 };
  };
}
