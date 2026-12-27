import { createApiClient, type ApiClient } from '@remeslobot/contracts';
import { authMiddleware } from './authMiddleware';
import { idempotencyMiddleware } from './idempotency/idempotencyMiddleware';
import { interruptedWriteRetry } from './interruptedWrites/interruptedWriteRetry';

export type ApiDependencies = {
  baseUrl: string;
  token: () => string | null;
  onUnauthorized: () => void;
  newIdempotencyKey: () => string;
  fetch?: typeof globalThis.fetch;
  /** Opakovat po připojení zápis přerušený výpadkem; `false` jen v testech, které to nezkoušejí. */
  retryInterruptedWrites?: boolean;
};

/**
 * Nejdelší doba jednoho požadavku na API. Zaseknutý požadavek jinak nemusí skončit a obrazovka
 * by čekala navždy. Platí jen pro tohoto klienta: odpověď Báry teče po WebSocketu z gateway.
 */
export const REQUEST_TIMEOUT_MS = 30_000;

/** Strop odeslání souboru (`multipart/form-data`): fotka má jednotky MB a na slabém signálu na stavbě by se do 30 s nevešla. */
export const UPLOAD_TIMEOUT_MS = 120_000;

function timeoutOf(input: RequestInfo | URL, init?: RequestInit): number {
  const headers = init?.headers === undefined && input instanceof Request ? input.headers : new Headers(init?.headers);

  return headers.get('Content-Type')?.startsWith('multipart/form-data') ? UPLOAD_TIMEOUT_MS : REQUEST_TIMEOUT_MS;
}

/**
 * Po stropu požadavek přeruší, volající dostane stejné selhání jako při výpadku sítě. Přeruší ho
 * i signál volajícího. Vlastní `AbortController`: `AbortSignal.timeout` neumí zrušit časovač
 * a `AbortSignal.any` nechává na signálu volajícího posluchače. `expo/fetch` se splní už po
 * hlavičkách, strop proto trvá do přečtení těla, na kopii, originál si přečte klient API.
 */
function withTimeout(fetch: typeof globalThis.fetch): typeof globalThis.fetch {
  return async (input, init) => {
    const controller = new AbortController();
    const abort = () => controller.abort();
    const callerSignal = init?.signal ?? (input instanceof Request ? input.signal : undefined);
    if (callerSignal?.aborted) abort();
    callerSignal?.addEventListener('abort', abort);
    const timer = setTimeout(abort, timeoutOf(input, init));
    try {
      const response = await fetch(input, { ...init, signal: controller.signal });
      await response.clone().arrayBuffer();

      return response;
    } finally {
      clearTimeout(timer);
      callerSignal?.removeEventListener('abort', abort);
    }
  };
}

/** Jediný klient API v aplikaci: generovaný z kontraktu, s tokenem, idempotenčním klíčem, časovým stropem a opakováním přerušeného zápisu. */
export function createApi(deps: ApiDependencies): ApiClient {
  const retry = interruptedWriteRetry(deps.token);
  const api = createApiClient(deps.baseUrl, { fetch: retry.around(withTimeout(deps.fetch ?? globalThis.fetch)) });
  api.use(authMiddleware(deps.token, deps.onUnauthorized), idempotencyMiddleware(deps.newIdempotencyKey));
  if (deps.retryInterruptedWrites !== false) api.use(retry.marker);

  return api;
}
