import { createApiClient, type ApiClient } from '@remeslobot/contracts';
import { authMiddleware } from './authMiddleware';
import { idempotencyMiddleware } from './idempotency/idempotencyMiddleware';

export type ApiDependencies = {
  baseUrl: string;
  token: () => string | null;
  onUnauthorized: () => void;
  newIdempotencyKey: () => string;
  fetch?: typeof globalThis.fetch;
};

/** Jediný klient API v aplikaci: generovaný z kontraktu, s tokenem a idempotenčním klíčem. */
export function createApi(deps: ApiDependencies): ApiClient {
  const api = createApiClient(deps.baseUrl, deps.fetch ? { fetch: deps.fetch } : {});
  api.use(authMiddleware(deps.token, deps.onUnauthorized), idempotencyMiddleware(deps.newIdempotencyKey));

  return api;
}
