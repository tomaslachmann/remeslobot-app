// Klient API generovaný z OpenAPI (ADR 0035). Typy v `schema.ts` se negenerují ručně:
// spusť `pnpm contracts` a CI zkontroluje, že odpovídají API.
import createClient, { type ClientOptions } from 'openapi-fetch';
import type { paths } from './schema.ts';

export type { components, paths } from './schema.ts';
export type { FailureCategory, ModelEvent, ModelEventType, StopReason } from './events.ts';
export type { Middleware } from 'openapi-fetch';

/** `options` předá klientovi např. vlastní `fetch` (testy). */
export function createApiClient(baseUrl: string, options: Omit<ClientOptions, 'baseUrl'> = {}) {
  return createClient<paths>({ ...options, baseUrl });
}

export type ApiClient = ReturnType<typeof createApiClient>;
