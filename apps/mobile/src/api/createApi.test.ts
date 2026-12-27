import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { fakeServer } from '@/testSupport/fakeServer';
import type { ApiClient } from '@remeslobot/contracts';
import { answer } from './answer';
import { multipartForm } from './multipart/multipartForm';
import { createApi, REQUEST_TIMEOUT_MS, PHOTO_TIMEOUT_MS } from './createApi';
import { IDEMPOTENCY_HEADER } from './idempotency/idempotencyMiddleware';
import { networkFailure } from './rejection';

it('klient aplikace posílá Accept: application/json vedle tokenu a idempotenčního klíče (#382)', async () => {
  const server = fakeServer(() => ({ status: 200, body: { status: 'ok' } }));
  server.setToken('t-1');
  await server.api.GET('/health');

  const headers = server.requests[0]?.headers;
  expect(headers?.get('Accept')).toBe('application/json');
  expect(headers?.get('Authorization')).toBe('Bearer t-1');
  expect(headers?.get(IDEMPOTENCY_HEADER)).toBe('key-1');
});

describe('časový strop požadavku', () => {
  beforeEach(() => vi.useFakeTimers());
  afterEach(() => vi.useRealTimers());

  /** Server, který neodpoví: požadavek skončí, až když ho někdo přeruší. */
  const silentFetch = vi.fn(
    (_input: RequestInfo | URL, init?: RequestInit) =>
      new Promise<Response>((_resolve, reject) => {
        init?.signal?.addEventListener('abort', () => reject(new DOMException('Aborted', 'AbortError')));
      }),
  );
  const api = (fetch: typeof globalThis.fetch) => createApi({ baseUrl: 'http://api.test/api', token: () => null, onUnauthorized: () => undefined, newIdempotencyKey: () => 'key-1', fetch });

  it('zaseknutý požadavek skončí po stropu jako výpadek sítě', async () => {
    const outcome = answer(api(silentFetch).GET('/health')).catch((error: unknown) => error);

    await vi.advanceTimersByTimeAsync(REQUEST_TIMEOUT_MS);

    expect(await outcome).toEqual(networkFailure);
  });

  it.each([
    ['fotka do rozhovoru má na slabý signál delší strop', PHOTO_TIMEOUT_MS, (client: ApiClient): Promise<unknown> => answer(
      client.PUT('/companies/{company}/conversation/files/{entry}', {
        params: { path: { company: 'c-1', entry: 'e-1' } },
        body: { file: 'photo.jpg' },
        ...multipartForm({}, { name: 'photo.jpg', type: 'image/jpeg', bytes: new Uint8Array([1]) }),
      }))],
    ['podpis protokolu, malý soubor, má strop jako ostatní požadavky', REQUEST_TIMEOUT_MS, (client: ApiClient): Promise<unknown> => answer(
      client.POST('/companies/{company}/handover-protocols/{protocol}/signature', {
        params: { path: { company: 'c-1', protocol: 'p-1' }, header: { [IDEMPOTENCY_HEADER]: 'key-1' } },
        body: { version: 1, file: 'signature.png' },
        ...multipartForm({ version: '1' }, { name: 'signature.png', type: 'image/png', bytes: new Uint8Array([1]) }),
      }))],
  ])('%s', async (_case, timeout, upload) => {
    let settled = false;
    // Bez opakování: po stropu by zápis čekal na signál ({@link interruptedWriteRetry}).
    const client = createApi({ baseUrl: 'http://api.test/api', token: () => null, onUnauthorized: () => undefined, newIdempotencyKey: () => 'key-1', fetch: silentFetch, retryInterruptedWrites: false });
    const outcome = upload(client)
      .catch((error: unknown) => error)
      .finally(() => (settled = true));

    await vi.advanceTimersByTimeAsync(timeout - 1);
    expect(settled).toBe(false);
    await vi.advanceTimersByTimeAsync(1);

    expect(await outcome).toEqual(networkFailure);
  });

  it('tělo odpovědi, které se nedočte, skončí po stropu jako výpadek sítě', async () => {
    const stuckBody = async (_input: RequestInfo | URL, init?: RequestInit) =>
      new Response(
        new ReadableStream({
          start: (controller) => init?.signal?.addEventListener('abort', () => controller.error(new DOMException('Aborted', 'AbortError'))),
        }),
      );
    const settled = vi.fn();
    void answer(api(stuckBody).GET('/health')).then(settled, settled);

    await vi.advanceTimersByTimeAsync(REQUEST_TIMEOUT_MS);

    expect(settled).toHaveBeenCalledWith(networkFailure);
  });

  it('před stropem požadavek běží dál', async () => {
    const settled = vi.fn();
    void api(silentFetch).GET('/health').catch(settled);

    await vi.advanceTimersByTimeAsync(REQUEST_TIMEOUT_MS - 1);

    expect(settled).not.toHaveBeenCalled();
  });

  it('dokončený požadavek po sobě nenechá běžet časovač', async () => {
    await api(async () => Response.json({ status: 'ok' })).GET('/health');

    expect(vi.getTimerCount()).toBe(0);
  });

  it('přerušení volajícím platí dál', async () => {
    const caller = new AbortController();
    const outcome = api(silentFetch).GET('/health', { signal: caller.signal }).catch((error: unknown) => error);
    await vi.advanceTimersByTimeAsync(0);

    caller.abort();

    expect(await outcome).toBeInstanceOf(DOMException);
  });
});
