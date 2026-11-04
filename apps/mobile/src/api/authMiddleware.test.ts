import { expect, it } from 'vitest';
import { fakeServer } from '../testSupport/fakeServer';

it('požadavek nese token a 401 dá vědět sezení', async () => {
  const server = fakeServer(() => ({ status: 401, body: { message: 'Přihlášení už neplatí. Přihlas se znovu.' } }));
  server.setToken('t-1');
  await server.api.GET('/me');

  expect(server.requests[0]?.headers.get('Authorization')).toBe('Bearer t-1');
  expect(server.unauthorizedCount()).toBe(1);
});

it('bez tokenu požadavek hlavičku nemá a 401 sezení neruší', async () => {
  const server = fakeServer(() => ({ status: 401, body: { message: 'Přihlášení už neplatí. Přihlas se znovu.' } }));
  await server.api.GET('/me');

  expect(server.requests[0]?.headers.has('Authorization')).toBe(false);
  expect(server.unauthorizedCount()).toBe(0);
});
