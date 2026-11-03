import { describe, expect, it } from 'vitest';
import { fakeServer } from '../../testSupport/fakeServer';
import { IDEMPOTENCY_HEADER } from './idempotencyMiddleware';
import { IdempotentWrite } from './IdempotentWrite';
import { uuidv7 } from './uuidv7';

describe('idempotenční klíč', () => {
  it('každý zápis nese klíč, čtení ne', async () => {
    const server = fakeServer(() => ({ status: 202, body: { expires_in: 600, resend_after: 60 } }));
    await server.api.POST('/auth/phone/code', { body: { phone: '+420603118427' } });
    await server.api.GET('/health');

    expect(server.requests[0]?.headers.get(IDEMPOTENCY_HEADER)).toBe('key-1');
    expect(server.requests[1]?.headers.has(IDEMPOTENCY_HEADER)).toBe(false);
  });

  it('opakování po výpadku uprostřed požadavku nese stejný klíč, další akce nový', async () => {
    const replies: ('network' | { status: number; body: unknown })[] = ['network', { status: 202, body: { expires_in: 600, resend_after: 60 } }, { status: 202, body: { expires_in: 600, resend_after: 60 } }];
    const server = fakeServer(() => replies.shift() ?? 'network');
    const write = new IdempotentWrite(server.newKey);
    const send = () => write.run((headers) => server.api.POST('/auth/phone/code', { body: { phone: '603118427' }, headers }));

    await expect(send()).rejects.toThrow();
    await send();
    await send();

    const keys = server.requests.map((request) => request.headers.get(IDEMPOTENCY_HEADER));
    expect(keys[0]).toBe(keys[1]);
    expect(keys[2]).not.toBe(keys[1]);
  });

  it('UUIDv7 nese čas a verzi 7', () => {
    const id = uuidv7(Date.UTC(2026, 10, 3), new Uint8Array(10).fill(0xff));

    expect(id).toMatch(/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/);
    expect(parseInt(id.replace(/-/g, '').slice(0, 12), 16)).toBe(Date.UTC(2026, 10, 3));
    expect(uuidv7(1, new Uint8Array(10)) < uuidv7(2, new Uint8Array(10))).toBe(true);
  });
});
