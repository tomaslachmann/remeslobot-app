import { onlineManager } from '@tanstack/react-query';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { answer } from '@/api/answer';
import { createApi, REQUEST_TIMEOUT_MS } from '@/api/createApi';
import { IDEMPOTENCY_HEADER } from '@/api/idempotency/idempotencyMiddleware';
import { multipartForm } from '@/api/multipart/multipartForm';
import { networkFailure } from '@/api/rejection';
import { MAX_WRITE_ATTEMPTS, RETRY_WINDOW_MS, SIGNAL_SETTLE_MS } from './interruptedWriteRetry';

const COMPANY = { company: 'c-1' };
const ANSWER_PATH = '/companies/c-1/proposals/p-1/answer';
const KEY = 'phone-key';
const written = { ok: true };

type Reply = { status: number; body?: unknown } | 'network' | 'silent' | 'bodyLost';

/** Klient API nad serverem, který odpovídá ze seznamu `replies`; poslední odpověď platí dál. Tělo čte jako síť: spotřebuje ho. */
function server(...replies: Reply[]) {
  const requests: { method: string; path: string; key: string | null; authorization: string | null; body: string }[] = [];
  const session = { token: 'token-1' as string | null };
  const fetch: typeof globalThis.fetch = async (input, init) => {
    const request = input as Request;
    requests.push({ method: request.method, path: new URL(request.url).pathname.replace(/^\/api/, ''), key: request.headers.get(IDEMPOTENCY_HEADER), authorization: request.headers.get('Authorization'), body: await request.text() });
    const reply = replies.length > 1 ? replies.shift() : replies[0];
    if (reply === 'network' || reply === undefined) throw new TypeError('Network request failed');
    if (reply === 'silent') {
      return new Promise((_resolve, reject) => init?.signal?.addEventListener('abort', () => reject(new DOMException('Aborted', 'AbortError'))));
    }

    if (reply === 'bodyLost') {
      // Server zápis přijal, hlavičky dorazily, tělo odpovědi se ztratilo: `withTimeout` ho čte na kopii.
      return Object.assign(Response.json({}), { clone: () => ({ arrayBuffer: () => Promise.reject(new TypeError('Network request failed')) }) });
    }

    return Response.json(reply.body ?? {}, { status: reply.status });
  };
  const api = createApi({ baseUrl: 'http://api.test/api', token: () => session.token, onUnauthorized: () => undefined, newIdempotencyKey: () => 'generated-key', fetch });

  return { api, requests, session };
}

type Client = ReturnType<typeof server>;

/** Rozhodnutí o návrhu s klíčem podle kontraktu. Výsledek nebo chybu si test přečte z `outcome`. */
function decide({ api }: Client) {
  const settled = vi.fn();
  const outcome = answer(api.POST('/companies/{company}/proposals/{proposal}/answer', { params: { path: { ...COMPANY, proposal: 'p-1' }, header: { [IDEMPOTENCY_HEADER]: KEY } }, body: { answer: { kind: 'ok' } } })).then(
    (value) => {
      settled(value);

      return value as unknown;
    },
    (error: unknown) => {
      settled(error);

      return error;
    },
  );

  return { outcome, settled };
}

const elapse = (ms: number) => vi.advanceTimersByTimeAsync(ms);
const signal = async (online: boolean) => {
  onlineManager.setOnline(online);
  await elapse(0);
};
/** Počká, až požadavek opravdu dojde na falešný server: tělo se čte mimo řízený čas. */
const reached = async (client: Client) => {
  while (client.requests.length === 0) await elapse(0);
  await elapse(0);
};
const decided = async (client: Client) => {
  const write = decide(client);
  await reached(client);

  return write;
};
/** Výpadek v půli požadavku: telefon ho ohlásí až po spadlém požadavku. */
const interrupted = async (client: Client) => {
  const write = await decided(client);
  await signal(false);

  return write;
};

// `setImmediate` zůstává skutečný: čte se jím tělo požadavku a bez něj by `await` výsledku občas visel.
beforeEach(() => vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout', 'Date'] }));
afterEach(() => {
  vi.useRealTimers();
  onlineManager.setOnline(true);
});

describe('zápis přerušený výpadkem', () => {
  it('se po připojení zopakuje se stejným klíčem, tělem i tokenem a volající dostane odpověď', async () => {
    const client = server('network', { status: 200, body: written });
    const { outcome } = await interrupted(client);

    await elapse(SIGNAL_SETTLE_MS + 10_000);
    expect(client.requests).toHaveLength(1);

    await signal(true);

    expect(await outcome).toEqual(written);
    const [first, second] = client.requests;
    expect(second).toEqual(first);
    expect(first?.key).toBe(KEY);
    expect(first?.path).toBe(ANSWER_PATH);
    expect(first?.authorization).toBe('Bearer token-1');
    expect(first?.body).toContain('"kind":"ok"');
    expect(vi.getTimerCount()).toBe(0);
  });

  it('po dobu čekání volající nedostane chybu: obrazovka dál ukazuje odesílání', async () => {
    const client = server('network');
    const { settled } = await interrupted(client);

    await elapse(RETRY_WINDOW_MS - 1);

    expect(settled).not.toHaveBeenCalled();
  });

  it('časový strop se počítá jako výpadek: nevíme, jestli došel', async () => {
    const client = server('silent', { status: 200, body: written });
    const { outcome } = await decided(client);

    await elapse(REQUEST_TIMEOUT_MS + SIGNAL_SETTLE_MS);

    expect(await outcome).toEqual(written);
    expect(client.requests.map(({ key }) => key)).toEqual([KEY, KEY]);
  });

  it('hlavičky úspěšného zápisu dorazily a tělo se ztratilo: opakuje se se stejným klíčem', async () => {
    const client = server('bodyLost', { status: 200, body: written });
    const { outcome } = await decided(client);

    await elapse(SIGNAL_SETTLE_MS);

    expect(await outcome).toEqual(written);
    expect(client.requests.map(({ key }) => key)).toEqual([KEY, KEY]);
  });

  it('spojení, které telefon za výpadek neoznačil, se zkusí znovu po krátké prodlevě, ne hned', async () => {
    const client = server('network', { status: 200, body: written });
    const { outcome } = await decided(client);

    await elapse(SIGNAL_SETTLE_MS - 1);
    expect(client.requests).toHaveLength(1);

    await elapse(1);

    expect(await outcome).toEqual(written);
    expect(client.requests).toHaveLength(2);
  });

  it('telefon ohlásí výpadek až během prodlevy: pokus se nespálí, čeká se na signál', async () => {
    const client = server('network', { status: 200, body: written });
    const { outcome } = await decided(client);
    await elapse(SIGNAL_SETTLE_MS - 1);
    await signal(false);

    await elapse(10_000);
    expect(client.requests).toHaveLength(1);

    await signal(true);

    expect(await outcome).toEqual(written);
    expect(client.requests).toHaveLength(2);
  });

  it('definitivní odmítnutí po připojení se ukáže jako dnes a znovu se nezkouší', async () => {
    const rejection = { code: 'already_decided', message: 'Už je rozhodnuto.' };
    const client = server('network', { status: 409, body: rejection });
    const { outcome } = await interrupted(client);
    await elapse(SIGNAL_SETTLE_MS);

    await signal(true);

    expect(await outcome).toMatchObject({ ...rejection, status: 409 });
    expect(client.requests).toHaveLength(2);
  });

  it('po posledním pokusu skončí jako výpadek sítě a víc se nezkouší', async () => {
    const client = server('network');
    const { outcome } = await decided(client);

    await elapse(SIGNAL_SETTLE_MS * MAX_WRITE_ATTEMPTS + 1_000);

    expect(await outcome).toEqual(networkFailure);
    expect(client.requests).toHaveLength(MAX_WRITE_ATTEMPTS);
    expect(new Set(client.requests.map(({ key }) => key))).toEqual(new Set([KEY]));
  });

  it('po sobě nenechá časovač ani odběr stavu sítě', async () => {
    const client = server('network');
    const { outcome } = await interrupted(client);

    await elapse(RETRY_WINDOW_MS);
    await outcome;

    expect(vi.getTimerCount()).toBe(0);
    expect(onlineManager.hasListeners()).toBe(false);
  });
});

describe('mez opakování', () => {
  it('signál, který se vrátí až po mezi, nic nepošle a volající dostane výpadek', async () => {
    const client = server('network', { status: 200, body: written });
    const { outcome } = await interrupted(client);

    await elapse(60_000);

    expect(await outcome).toEqual(networkFailure);
    await signal(true);
    await elapse(SIGNAL_SETTLE_MS);
    expect(client.requests).toHaveLength(1);
  });

  it('těsně před mezí se ještě opakuje', async () => {
    const client = server('network', { status: 200, body: written });
    const { outcome } = await interrupted(client);

    await elapse(59_999);
    await signal(true);

    expect(await outcome).toEqual(written);
  });

  it('mez běží od prvního odeslání: druhý výpadek ji neprodlouží', async () => {
    const client = server('network', 'network', { status: 200, body: written });
    const { outcome } = await interrupted(client);

    await elapse(50_000);
    await signal(true);
    while (client.requests.length < 2) await elapse(0);
    await signal(false);
    await elapse(15_000);
    await signal(true);
    await elapse(SIGNAL_SETTLE_MS);

    expect(await outcome).toEqual(networkFailure);
    expect(client.requests).toHaveLength(2);
  });

  it('aplikace po hodině v pozadí zastaralé schválení nepošle: rozhodují hodiny, ne časovač', async () => {
    const client = server('network', { status: 200, body: written });
    const { outcome } = await interrupted(client);
    await elapse(SIGNAL_SETTLE_MS);

    vi.setSystemTime(Date.now() + 3_600_000);
    await signal(true);

    expect(await outcome).toEqual(networkFailure);
    expect(client.requests).toHaveLength(1);
  });

  it('i prodleva, která doběhla až po hodině v pozadí, další pokus zastaví', async () => {
    const client = server('network', { status: 200, body: written });
    const { outcome } = await interrupted(client);
    await signal(true);

    vi.setSystemTime(Date.now() + 3_600_000);
    await elapse(SIGNAL_SETTLE_MS);

    expect(await outcome).toEqual(networkFailure);
    expect(client.requests).toHaveLength(1);
  });

  it('po odhlášení se během čekání nic nepošle', async () => {
    const client = server('network', { status: 200, body: written });
    const { outcome } = await interrupted(client);
    await elapse(SIGNAL_SETTLE_MS);

    client.session.token = null;
    await signal(true);

    expect(await outcome).toEqual(networkFailure);
    expect(client.requests).toHaveLength(1);
  });

  it('po změně účtu se cizí zápis pod novým přihlášením nepošle', async () => {
    const client = server('network', { status: 200, body: written });
    const { outcome } = await interrupted(client);
    await elapse(SIGNAL_SETTLE_MS);

    client.session.token = 'token-2';
    await signal(true);

    expect(await outcome).toEqual(networkFailure);
    expect(client.requests).toHaveLength(1);
  });
});

describe('co se neopakuje', () => {
  it('zápis, který začal bez signálu, jde jednou, hned skončí a po připojení se nevrátí', async () => {
    const client = server('network', { status: 200, body: written });
    await signal(false);
    const { outcome } = decide(client);

    expect(await outcome).toEqual(networkFailure);

    await signal(true);
    await elapse(RETRY_WINDOW_MS);
    expect(client.requests).toHaveLength(1);
    expect(vi.getTimerCount()).toBe(0);
  });

  it.each([
    [500, { message: 'Chyba' }],
    [422, { code: 'invalid', message: 'Neplatné' }],
    [401, { message: 'Odhlášeno' }],
  ])('odpověď serveru %i je konečná', async (status, body) => {
    const client = server({ status, body }, { status: 200, body: written });
    const { outcome } = await decided(client);

    await outcome;
    await elapse(RETRY_WINDOW_MS);

    expect(client.requests).toHaveLength(1);
  });

  it('čtení', async () => {
    const client = server('network', { status: 200, body: { status: 'ok' } });

    await expect(answer(client.api.GET('/health'))).rejects.toEqual(networkFailure);
    await elapse(RETRY_WINDOW_MS);

    expect(client.requests).toHaveLength(1);
  });

  it('kód SMS: server klíč nebere, i když ho aplikace v hlavičce posílá', async () => {
    const client = server('network', { status: 202, body: {} });

    await expect(answer(client.api.POST('/auth/phone/code', { body: { phone: '603118427' }, headers: { [IDEMPOTENCY_HEADER]: KEY } }))).rejects.toEqual(networkFailure);
    await elapse(RETRY_WINDOW_MS);

    expect(client.requests).toHaveLength(1);
  });

  it('přihlášení kódem: jednorázový kód by podruhé neprošel', async () => {
    const client = server('network');

    await expect(answer(client.api.POST('/auth/{method}', { params: { path: { method: 'sms' } }, body: { phone: '603118427', code: '123456', device: { id: 'd-1', platform: 'ios' } } }))).rejects.toEqual(networkFailure);
    await elapse(RETRY_WINDOW_MS);

    expect(client.requests).toHaveLength(1);
  });

  it('odhlášení', async () => {
    const client = server('network');

    await expect(answer(client.api.DELETE('/auth/token', { headers: { [IDEMPOTENCY_HEADER]: KEY } }))).rejects.toEqual(networkFailure);
    await elapse(RETRY_WINDOW_MS);

    expect(client.requests).toHaveLength(1);
  });

  it('přerušení volajícím', async () => {
    const client = server('network', { status: 200, body: written });
    const caller = new AbortController();
    const outcome = answer(client.api.POST('/companies/{company}/proposals/{proposal}/answer', { signal: caller.signal, params: { path: { ...COMPANY, proposal: 'p-1' }, header: { [IDEMPOTENCY_HEADER]: KEY } }, body: { answer: { kind: 'ok' } } })).catch((error: unknown) => error);
    await reached(client);

    caller.abort();
    await elapse(SIGNAL_SETTLE_MS);

    expect(await outcome).toEqual(networkFailure);
    expect(client.requests).toHaveLength(1);
  });
});

describe('zápisy, které se opakují', () => {
  const retried = async (client: Client, write: () => Promise<unknown>) => {
    const outcome = write();
    await reached(client);
    await elapse(SIGNAL_SETTLE_MS);
    await outcome;

    return client.requests;
  };

  it('zpráva do místnosti', async () => {
    const client = server('network', { status: 201, body: written });
    const requests = await retried(client, () => answer(client.api.POST('/companies/{company}/rooms/{room}/messages', { params: { path: { ...COMPANY, room: 'r-1' }, header: { [IDEMPOTENCY_HEADER]: KEY } }, body: { text: 'Budu tam v 8.', channel: 'sms' } })));

    expect(requests.map(({ key, body }) => [key, body])).toEqual([
      [KEY, '{"text":"Budu tam v 8.","channel":"sms"}'],
      [KEY, '{"text":"Budu tam v 8.","channel":"sms"}'],
    ]);
  });

  it('vrácení zprávy (POST bez těla)', async () => {
    const client = server('network', { status: 200, body: written });
    const requests = await retried(client, () => answer(client.api.POST('/companies/{company}/rooms/{room}/messages/{message}/undo', { params: { path: { ...COMPANY, room: 'r-1', message: 'm-1' }, header: { [IDEMPOTENCY_HEADER]: KEY } } })));

    expect(requests.map(({ key }) => key)).toEqual([KEY, KEY]);
  });

  it('zpráva Báře: klíčem je ID záznamu v adrese', async () => {
    const client = server('network', { status: 200, body: written });
    const requests = await retried(client, () => answer(client.api.PUT('/companies/{company}/conversation/messages/{entry}', { params: { path: { ...COMPANY, entry: 'entry-1' } }, body: { text: 'Ahoj' } })));

    expect(requests.map(({ path, body }) => [path, body])).toEqual([
      ['/companies/c-1/conversation/messages/entry-1', '{"text":"Ahoj"}'],
      ['/companies/c-1/conversation/messages/entry-1', '{"text":"Ahoj"}'],
    ]);
  });
  it('fotka Báře: klíčem je ID záznamu v adrese a jde znovu celá', async () => {
    const client = server('network', { status: 200, body: written });
    const requests = await retried(client, () =>
      answer(
        client.api.PUT('/companies/{company}/conversation/files/{entry}', {
          params: { path: { ...COMPANY, entry: 'entry-1' } },
          body: { file: 'photo.jpg' },
          ...multipartForm({ text: 'Účtenka' }, { name: 'photo.jpg', type: 'image/jpeg', bytes: new Uint8Array([1, 2]) }),
        }),
      ),
    );

    expect(requests.map(({ path }) => path)).toEqual(['/companies/c-1/conversation/files/entry-1', '/companies/c-1/conversation/files/entry-1']);
    expect(requests[1]?.body).toBe(requests[0]?.body);
    expect(requests[1]?.body).toContain('Účtenka');
  });

});
