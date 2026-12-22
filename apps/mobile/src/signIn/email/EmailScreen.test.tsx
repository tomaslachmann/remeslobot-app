import { act } from 'react';
import type { TestInstance } from 'test-renderer';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { networkFailure } from '@/api/rejection';
import { fakeServices } from '@/testSupport/fakeServices';
import { nativeSystem, resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, byLabel, renderNative, tap, textsOf, unmountAll } from '@/testSupport/renderNative';
import { provideServices } from '@/testSupport/servicesMock';
import { EmailScreen } from './EmailScreen';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router/react-navigation', async () => (await import('@/testSupport/nativeMock')).navigationMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

beforeEach(resetNativeSystem);
afterEach(unmountAll);

const phoneCode = { phone: '603118427', code: '482913' };
const invalidEmail = 'Tohle není platná e-mailová adresa.';
const rejection = (code: string, message: string) => ({ status: 422, body: { message, code, retry_after: null } });

/** Obrazovka e-mailu nad serverem s danou odpovědí; přihlášení telefonem čeká v paměti. */
async function asking(reply: { status: number; body: unknown } | 'network', { waiting = true } = {}) {
  const { server, services } = fakeServices(() => reply);
  if (waiting) services.pending.set({ method: 'phone', credentials: phoneCode });
  provideServices(services);

  return { screen: await renderNative(<EmailScreen />), server, pending: services.pending };
}

const field = (screen: TestInstance) => byLabel(screen, 'E-mail');
const next = (screen: TestInstance) => buttonNamed(screen, 'Pokračovat');

async function tapNext(screen: TestInstance) {
  await tap(next(screen));
  await vi.waitFor(() => expect(next(screen)?.props.accessibilityState.busy).not.toBe(true));
}

async function send(screen: TestInstance, email: string) {
  await act(async () => field(screen)?.props.onChangeText(email));
  await tapNext(screen);
}

it('bez e-mailu nejde pokračovat', async () => {
  const { screen, server } = await asking(rejection('consents_required', 'Chybí souhlasy.'));

  expect(next(screen)?.props.accessibilityState.disabled).toBe(true);
  await send(screen, '   ');
  expect(next(screen)?.props.accessibilityState.disabled).toBe(true);
  expect(server.requests).toEqual([]);
});

it('platný e-mail odejde s kódem z SMS, zůstane u čekajícího přihlášení a pokračuje se na souhlasy', async () => {
  const { screen, server, pending } = await asking(rejection('consents_required', 'Chybí souhlasy.'));
  await send(screen, ' jan@example.cz ');

  expect(server.requests.map((request) => request.path)).toEqual(['/auth/phone']);
  expect(server.requests[0]?.body).toMatchObject({ ...phoneCode, email: 'jan@example.cz' });
  expect(pending.get()).toEqual({ method: 'phone', credentials: { ...phoneCode, email: 'jan@example.cz' } });
  expect(nativeSystem.navigations).toEqual([{ method: 'push', href: '/consents' }]);
});

it('neplatný e-mail ukáže důvod u pole a dál se nejde', async () => {
  const { screen, pending } = await asking(rejection('invalid_email', invalidEmail));
  await send(screen, 'jan@');

  expect(field(screen)?.props.accessibilityHint).toContain(invalidEmail);
  expect(pending.get()).toEqual({ method: 'phone', credentials: phoneCode });
  expect(nativeSystem.navigations).toEqual([]);
});

it('jiné odmítnutí ukáže obrazovka, pole v chybě není', async () => {
  const { screen } = await asking(rejection('invalid_code', 'Kód nesouhlasí nebo vypršel.'));
  await send(screen, 'jan@example.cz');

  expect(textsOf(screen)).toContain('Kód nesouhlasí nebo vypršel.');
  expect(field(screen)?.props.accessibilityHint ?? '').not.toContain('Kód nesouhlasí');
  expect(nativeSystem.navigations).toEqual([]);
});

it('výpadek sítě ukáže obrazovka, e-mail v poli zůstane a dál se nejde', async () => {
  const { screen, pending } = await asking('network');
  await send(screen, 'jan@example.cz');

  expect(textsOf(screen)).toContain(networkFailure.message);
  expect(field(screen)?.props.value).toBe('jan@example.cz');
  expect(field(screen)?.props.accessibilityHint ?? '').not.toContain(networkFailure.message);
  expect(pending.get()).toEqual({ method: 'phone', credentials: phoneCode });
  expect(nativeSystem.navigations).toEqual([]);
});

it('po výpadku další ťuknutí nese stejný klíč, po změně e-mailu nový', async () => {
  const { screen, server } = await asking('network');
  await send(screen, 'jan@example.cz');
  await tapNext(screen);
  await send(screen, 'jana@example.cz');

  const [first, repeated, changed] = server.requests.map(({ headers }) => headers.get('Idempotency-Key'));
  expect(server.requests).toHaveLength(3);
  expect(first).toMatch(/^uuid-/);
  expect(repeated).toBe(first);
  expect(changed).toMatch(/^uuid-/);
  expect(changed).not.toBe(first);
});

const unverified = rejection('email_unverified', 'Ověř nejdřív e-mail.');
const sent = { status: 202, body: { code_length: 6, expires_in: 600, resend_after: 60 } };
const codeRoute = (email = 'jan@example.cz', resendAfter = '60') => ({ method: 'push', href: { pathname: '/email-code', params: { email, resendAfter, codeLength: '6' } } });
const codeRequests = (requests: { path: string }[]) => requests.filter((request) => request.path === '/auth/email/code');

/** Server, který ověřený e-mail žádá; na odeslání kódu odpoví `code`. */
async function requiringProof(code: { status: number; body: unknown } | 'network' = sent) {
  const { server, services } = fakeServices((request) => (request.path === '/auth/email/code' ? code : unverified));
  services.pending.set({ method: 'phone', credentials: phoneCode });
  provideServices(services);

  return { screen: await renderNative(<EmailScreen />), server, pending: services.pending };
}

/** Pošle e-mail teď a po `seconds` sekundách znovu ťukne na „Pokračovat“. */
async function returningAfter(screen: TestInstance, seconds: number) {
  const now = vi.spyOn(Date, 'now').mockReturnValue(1_000_000);
  await send(screen, 'jan@example.cz');
  now.mockReturnValue(1_000_000 + seconds * 1000);
  await tapNext(screen);
}

it('když server žádá ověřený e-mail, pošle kód a pokračuje na jeho obrazovku', async () => {
  const { screen, server } = await requiringProof();
  await send(screen, ' jan@example.cz ');

  expect(server.requests.map((request) => request.path)).toEqual(['/auth/phone', '/auth/email/code']);
  expect(server.requests[1]?.body).toEqual({ email: 'jan@example.cz' });
  expect(nativeSystem.navigations).toEqual([codeRoute()]);
});

it('po návratu z kódu se na tutéž adresu nový neposílá a odpočet pokračuje, kde byl', async () => {
  const { screen, server } = await requiringProof();
  await returningAfter(screen, 45);

  expect(codeRequests(server.requests)).toHaveLength(1);
  expect(nativeSystem.navigations).toEqual([codeRoute(), codeRoute('jan@example.cz', '15')]);
});

it('po vypršení platnosti kódu pošle nový', async () => {
  const { screen, server } = await requiringProof();
  await returningAfter(screen, 600);

  expect(codeRequests(server.requests)).toHaveLength(2);
});

it('po použitém kódu (k adrese už je doklad) pošle nový', async () => {
  const { screen, server, pending } = await requiringProof();
  await send(screen, 'jan@example.cz');
  pending.set({ method: 'phone', credentials: { ...phoneCode, email: 'jan@example.cz', email_proof: 'prošlý' } });
  await tapNext(screen);

  expect(codeRequests(server.requests)).toHaveLength(2);
});

it('po změně adresy pošle kód na novou', async () => {
  const { screen, server } = await requiringProof();
  await send(screen, 'jan@example.cz');
  await send(screen, 'jana@example.cz');

  expect(codeRequests(server.requests)).toHaveLength(2);
  expect(nativeSystem.navigations).toEqual([codeRoute(), codeRoute('jana@example.cz')]);
});

it('výpadek sítě při posílání kódu ukáže obrazovka a na kód se nejde', async () => {
  const { screen } = await requiringProof('network');
  await send(screen, 'jan@example.cz');

  expect(textsOf(screen)).toContain(networkFailure.message);
  expect(nativeSystem.navigations).toEqual([]);
});

it('neodeslaný kód ukáže důvod a na obrazovku kódu se nejde', async () => {
  const message = 'Kód se nepodařilo poslat. Zkus to znovu.';
  const { screen } = await requiringProof(rejection('code_not_sent', message));
  await send(screen, 'jan@example.cz');

  expect(textsOf(screen)).toContain(message);
  expect(nativeSystem.navigations).toEqual([]);
});

it('bez čekajícího přihlášení (restart aplikace) nic neodešle a začne od uvítání', async () => {
  const { screen, server } = await asking(rejection('consents_required', 'Chybí souhlasy.'), { waiting: false });
  await send(screen, 'jan@example.cz');

  expect(server.requests).toEqual([]);
  expect(nativeSystem.navigations).toEqual([{ method: 'replace', href: '/(auth)' }]);
});
