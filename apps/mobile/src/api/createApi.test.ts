import { expect, it } from 'vitest';
import { fakeServer } from '../testSupport/fakeServer';
import { IDEMPOTENCY_HEADER } from './idempotency/idempotencyMiddleware';

it('klient aplikace posílá Accept: application/json vedle tokenu a idempotenčního klíče (#382)', async () => {
  const server = fakeServer(() => ({ status: 200, body: { status: 'ok' } }));
  server.setToken('t-1');
  await server.api.GET('/health');

  const headers = server.requests[0]?.headers;
  expect(headers?.get('Accept')).toBe('application/json');
  expect(headers?.get('Authorization')).toBe('Bearer t-1');
  expect(headers?.get(IDEMPOTENCY_HEADER)).toBe('key-1');
});
