import type { paths } from '@remeslobot/contracts';
import { describe, expect, it } from 'vitest';
import { fakeServer } from '../../testSupport/fakeServer';
import { IDEMPOTENCY_HEADER } from './idempotencyMiddleware';
import { IdempotentWrite } from './IdempotentWrite';
import { uuidv7 } from './uuidv7';

type PhoneCodeSentBody = paths['/auth/phone/code']['post']['responses'][202]['content']['application/json'];

/** Atrapa odpovědi podle kontraktu: typecheck ji shodí, když kontrakt přidá nebo změní pole. */
const sent = { status: 202, body: { code_length: 6, expires_in: 600, resend_after: 60 } satisfies PhoneCodeSentBody };

describe('idempotenční klíč', () => {
  it('každý požadavek nese klíč, i čtení', async () => {
    const server = fakeServer(() => sent);
    await server.api.POST('/auth/phone/code', { body: { phone: '+420603118427' } });
    await server.api.GET('/health');

    expect(server.requests.map((request) => request.headers.get(IDEMPOTENCY_HEADER))).toEqual(['key-1', 'key-2']);
  });

  it('opakování po výpadku uprostřed požadavku nese stejný klíč, další akce nový', async () => {
    const replies: ('network' | typeof sent)[] = ['network', sent, sent];
    const server = fakeServer(() => replies.shift() ?? 'network');
    const write = new IdempotentWrite(server.newKey);
    const send = () => write.run((key) => server.api.POST('/auth/phone/code', { body: { phone: '603118427' }, headers: key.headers() }));

    await expect(send()).rejects.toThrow();
    await send();
    await send();

    const keys = server.requests.map((request) => request.headers.get(IDEMPOTENCY_HEADER));
    expect(keys[0]).toBe(keys[1]);
    expect(keys[2]).not.toBe(keys[1]);
  });

  it('změna vstupu po výpadku začne novou akci s novým klíčem', async () => {
    const replies: ('network' | typeof sent)[] = ['network', sent];
    const server = fakeServer(() => replies.shift() ?? 'network');
    const write = new IdempotentWrite(server.newKey);
    const send = (phone: string) => write.run((key) => server.api.POST('/auth/phone/code', { body: { phone }, headers: key.headers() }));

    await expect(send('603118427')).rejects.toThrow();
    write.reset();
    await send('603118428');

    const keys = server.requests.map((request) => request.headers.get(IDEMPOTENCY_HEADER));
    expect(keys[1]).not.toBe(keys[0]);
  });

  it('UUIDv7 nese čas a verzi 7', () => {
    const id = uuidv7(Date.UTC(2026, 10, 3), new Uint8Array(10).fill(0xff));

    expect(id).toMatch(/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/);
    expect(parseInt(id.replace(/-/g, '').slice(0, 12), 16)).toBe(Date.UTC(2026, 10, 3));
    expect(uuidv7(1, new Uint8Array(10)) < uuidv7(2, new Uint8Array(10))).toBe(true);
  });
});
