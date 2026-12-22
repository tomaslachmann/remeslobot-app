import { act } from 'react';
import type { TestInstance } from 'test-renderer';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { networkFailure } from '@/api/rejection';
import type { Recorded } from '@/testSupport/fakeServer';
import { fakeServices } from '@/testSupport/fakeServices';
import { nativeSystem, resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, byLabel, renderNative, tap, textsOf, unmountAll } from '@/testSupport/renderNative';
import { provideServices } from '@/testSupport/servicesMock';
import { EmailCodeScreen } from './EmailCodeScreen';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router/react-navigation', async () => (await import('@/testSupport/nativeMock')).navigationMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

beforeEach(resetNativeSystem);
afterEach(unmountAll);

const email = 'jan@example.cz';
const phoneCode = { phone: '603118427', code: '482913' };
type Reply = { status: number; body?: unknown } | 'network';

const rejection = (status: number, code: string, message: string): Reply => ({ status, body: { message, code, retry_after: null } });
const verified: Reply = { status: 200, body: { email_proof: 'proof-1', expires_in: 600 } };
const needsConsents = rejection(422, 'consents_required', 'Chybí souhlasy.');

/** Obrazovka kódu nad serverem, který odpovídá podle cesty; čekající přihlášení telefonem je v paměti. */
async function entering(replies: (request: Recorded) => Reply, { waiting = true, resendAfter = 0 } = {}) {
  const { server, services } = fakeServices(replies);
  if (waiting) services.pending.set({ method: 'phone', credentials: phoneCode });
  provideServices(services);

  return { screen: await renderNative(<EmailCodeScreen email={email} sent={{ resendAfter, codeLength: 6 }} />), server, pending: services.pending };
}

const byPath = (confirm: () => Reply, signIn: () => Reply = () => needsConsents) => (request: Recorded) =>
  request.path === '/auth/email/confirm' ? confirm() : signIn();

const field = (screen: TestInstance) => byLabel(screen, 'Kód z e-mailu');
const next = (screen: TestInstance) => buttonNamed(screen, 'Pokračovat');

async function type(screen: TestInstance, code: string) {
  await act(async () => field(screen)?.props.onChangeText(code));
}

async function tapNext(screen: TestInstance) {
  await tap(next(screen));
  await vi.waitFor(() => expect(next(screen)?.props.accessibilityState.busy).not.toBe(true));
}

async function send(screen: TestInstance, code = '123456') {
  await type(screen, code);
  await tapNext(screen);
}

const paths = (requests: Recorded[]) => requests.map((request) => request.path);

it('ukáže, kam kód odešel, a bez kódu nejde pokračovat', async () => {
  const { screen, server } = await entering(() => verified);

  expect(textsOf(screen)).toContain(`Poslali jsme ho na ${email}.`);
  expect(field(screen)).toBeDefined();
  expect(next(screen)?.props.accessibilityState.disabled).toBe(true);
  expect(server.requests).toEqual([]);
});

it('správný kód vydá doklad, pošle ho s čekajícím přihlášením a pokračuje na souhlasy', async () => {
  const { screen, server, pending } = await entering(byPath(() => verified));
  await send(screen);

  expect(server.requests[0]?.body).toEqual({ email, code: '123456' });
  expect(server.requests[1]?.path).toBe('/auth/phone');
  expect(server.requests[1]?.body).toMatchObject({ ...phoneCode, email, email_proof: 'proof-1' });
  expect(pending.get()?.credentials).toEqual({ ...phoneCode, email, email_proof: 'proof-1' });
  expect(nativeSystem.navigations).toEqual([{ method: 'push', href: '/consents' }]);
});

it('po ověření kódu zůstane doklad u čekajícího přihlášení, i když registrace nedoběhne', async () => {
  const { screen, pending } = await entering(byPath(() => verified, () => 'network'));
  await send(screen);

  expect(pending.get()?.credentials).toEqual({ ...phoneCode, email, email_proof: 'proof-1' });
});

it.each([
  ['špatný nebo prošlý kód', rejection(422, 'invalid_code', 'Kód nesouhlasí nebo vypršel.'), 'Kód nesouhlasí nebo vypršel.'],
  ['příliš pokusů', rejection(429, 'locked', 'Příliš mnoho špatných pokusů, zkus to později.'), 'Příliš mnoho špatných pokusů, zkus to později.'],
  ['výpadek sítě', 'network' as const, networkFailure.message],
])('%s ukáže důvod a dál se nejde', async (_, reply, message) => {
  const { screen, server, pending } = await entering(byPath(() => reply));
  await send(screen);

  expect(textsOf(screen)).toContain(message);
  expect(paths(server.requests)).toEqual(['/auth/email/confirm']);
  expect(pending.get()?.credentials).toEqual(phoneCode);
  expect(nativeSystem.navigations).toEqual([]);
});

it('po výpadku registrace se kód znovu neověřuje, pošle se už vydaný doklad', async () => {
  let drop = true;
  const { screen, server } = await entering(byPath(() => verified, () => (drop ? 'network' : needsConsents)));
  await send(screen);
  expect(textsOf(screen)).toContain(networkFailure.message);

  drop = false;
  await tapNext(screen);

  expect(paths(server.requests)).toEqual(['/auth/email/confirm', '/auth/phone', '/auth/phone']);
  expect(nativeSystem.navigations).toEqual([{ method: 'push', href: '/consents' }]);
});

it('neplatný doklad ukáže „Ověř nejdřív e-mail.“ a další ťuknutí kód ověřuje znovu', async () => {
  const { screen, server } = await entering(byPath(() => verified, () => rejection(422, 'email_unverified', 'Ověř nejdřív e-mail.')));
  await send(screen);
  await tapNext(screen);

  expect(textsOf(screen)).toContain('Ověř nejdřív e-mail.');
  expect(paths(server.requests)).toEqual(['/auth/email/confirm', '/auth/phone', '/auth/email/confirm', '/auth/phone']);
});

it('„Poslat znovu“ jde až po odpočtu', async () => {
  const { screen, server } = await entering(() => verified, { resendAfter: 60 });
  const resend = buttonNamed(screen, 'Poslat znovu za 1:00');

  expect(resend?.props.accessibilityState.disabled).toBe(true);
  expect(server.requests).toEqual([]);
});

it('„Poslat znovu“ pošle kód na tutéž adresu', async () => {
  const { screen, server } = await entering(() => ({ status: 202, body: { code_length: 6, expires_in: 600, resend_after: 60 } }));
  await tap(buttonNamed(screen, 'Poslat znovu'));
  await vi.waitFor(() => expect(buttonNamed(screen, 'Poslat znovu za 1:00')).toBeDefined());

  expect(paths(server.requests)).toEqual(['/auth/email/code']);
  expect(server.requests[0]?.body).toEqual({ email });
});

it('„Změnit e-mail“ se vrátí o obrazovku zpět', async () => {
  const { screen } = await entering(() => verified);
  await tap(buttonNamed(screen, 'Změnit e-mail'));

  expect(nativeSystem.navigations).toEqual([{ method: 'back' }]);
});

it('bez čekajícího přihlášení (restart aplikace) začne od uvítání', async () => {
  const { screen, server } = await entering(byPath(() => verified), { waiting: false });
  await send(screen);

  expect(paths(server.requests)).toEqual(['/auth/email/confirm']);
  expect(nativeSystem.navigations).toEqual([{ method: 'replace', href: '/(auth)' }]);
});
