// Klient API generovaný z OpenAPI (ADR 0035). Typy v `schema.ts` se negenerují ručně:
// spusť `pnpm contracts` a CI zkontroluje, že odpovídají API.
import createClient from 'openapi-fetch';
import type { paths } from './schema.ts';

export type { components, paths } from './schema.ts';
export type { FailureCategory, ModelEvent, ModelEventType, StopReason } from './events.ts';

export function createApiClient(baseUrl: string) {
  return createClient<paths>({ baseUrl });
}

export type ApiClient = ReturnType<typeof createApiClient>;
