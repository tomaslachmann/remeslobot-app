import type { ApiClient } from '@remeslobot/contracts';
import { createApi } from '@/api/createApi';
import type { SecretStore } from '@/storage/SecretStore';

/** Zaznamenaný požadavek; `query` jsou parametry adresy (`job_id=…&limit=50`). */
export type Recorded = { method: string; path: string; query: Record<string, string>; headers: Headers; body: unknown };
/** `text`: syrové tělo (např. HTML z proxy) místo JSON; `headers` k němu (PDF s `Content-Disposition`). */
type Reply = { status: number; body?: unknown; text?: string; headers?: Record<string, string> } | 'network';
type Handler = (request: Recorded) => Reply | Promise<Reply>;

/**
 * Falešný server pro testy přes šev klienta API: zaznamená požadavky (metoda, cesta, parametry,
 * hlavičky, tělo) a odpoví podle `handler`. `'network'` = výpadek sítě uprostřed požadavku;
 * odpověď jako `Promise` dorazí, až ji test pustí (pozdní odpověď). Opakování přerušeného zápisu
 * je vypnuté, zapne si ho test, který ho zkouší.
 */
export function fakeServer(handler: Handler, { retryInterruptedWrites = false } = {}) {
  const requests: Recorded[] = [];
  let token: string | null = null;
  let unauthorized = 0;
  let counter = 0;
  const fetch = async (input: RequestInfo | URL, init?: RequestInit): Promise<Response> => {
    const request = input instanceof Request ? input : new Request(input, init);
    const text = await request.clone().text();
    const url = new URL(request.url);
    const recorded = { method: request.method, path: url.pathname.replace(/^\/api/, ''), query: Object.fromEntries(url.searchParams), headers: request.headers, body: text === '' ? undefined : JSON.parse(text) };
    requests.push(recorded);
    const reply = await handler(recorded);
    if (reply === 'network') throw new TypeError('Network request failed');

    if (reply.text !== undefined) return new Response(reply.text, { status: reply.status, headers: { 'Content-Type': 'text/html', ...reply.headers } });

    return reply.body === undefined ? new Response(null, { status: reply.status }) : Response.json(reply.body, { status: reply.status });
  };
  const api: ApiClient = createApi({
    baseUrl: 'http://api.test/api',
    token: () => token,
    onUnauthorized: () => {
      unauthorized++;
    },
    newIdempotencyKey: () => `key-${++counter}`,
    fetch,
    retryInterruptedWrites,
  });

  return {
    api,
    requests,
    setToken: (value: string | null) => {
      token = value;
    },
    unauthorizedCount: () => unauthorized,
    newKey: () => `key-${++counter}`,
  };
}

export function memoryStore(initial: Record<string, string> = {}): SecretStore & { values: Map<string, string> } {
  const values = new Map(Object.entries(initial));

  return {
    values,
    get: async (key) => values.get(key) ?? null,
    set: async (key, value) => {
      values.set(key, value);
    },
    delete: async (key) => {
      values.delete(key);
    },
  };
}

/** Parťák zkušební firmy, jak ho posílá API (#457): výchozí dvojice. */
const assistant = {
  name: 'Bára',
  gender: 'female' as const,
  forms: { genitive: 'Báry', dative: 'Báře', accusative: 'Báru', instrumental: 'Bárou', possessive_plural: 'Bářiny' },
  sample_url: null,
};

/** Dvojice Tomáš, jak ji posílá API (`AssistantPair`): mužský rod a psané tvary jména. */
export const tomasAssistant = {
  name: 'Tomáš',
  gender: 'male' as const,
  forms: { genitive: 'Tomáše', dative: 'Tomášovi', accusative: 'Tomáše', instrumental: 'Tomášem', possessive_plural: 'Tomášovy' },
  sample_url: null,
};

/** Pásmo firmy v testech je pásmo, ve kterém běží test, ať místní časy fixtur sedí; jiné pásmo než telefon hlídá `companyTimeZone.test.tsx`. */
export const me = { id: 'user-1', name: 'František Hájek', gender: null, missing: [] as string[], companies: [{ id: 'company-1', name: 'Hájek', role: 'owner' as const, timezone: Intl.DateTimeFormat().resolvedOptions().timeZone, assistant }] };
