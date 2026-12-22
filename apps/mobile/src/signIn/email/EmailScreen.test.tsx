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

it('bez čekajícího přihlášení (restart aplikace) nic neodešle a začne od uvítání', async () => {
  const { screen, server } = await asking(rejection('consents_required', 'Chybí souhlasy.'), { waiting: false });
  await send(screen, 'jan@example.cz');

  expect(server.requests).toEqual([]);
  expect(nativeSystem.navigations).toEqual([{ method: 'replace', href: '/(auth)' }]);
});
