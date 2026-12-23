import { onlineManager, QueryClientProvider } from '@tanstack/react-query';
import { act } from 'react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { networkFailure } from '@/api/rejection';
import { createQueryClient } from '@/query/createQueryClient';
import { settle } from '@/testSupport/conversationScreen';
import { me, type Recorded } from '@/testSupport/fakeServer';
import { fakeServices } from '@/testSupport/fakeServices';
import { nativeSystem, resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, byType, renderNative, tap, textsOf, unmountAll } from '@/testSupport/renderNative';
import { provideServices } from '@/testSupport/servicesMock';
import { AccountDeletionStrip, PENDING_REFRESH_MS } from './AccountDeletionStrip';
import { DeleteAccountAction } from './DeleteAccountAction';
import { deletionTexts as texts } from './deletionTexts';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

/* Smazání účtu v aplikaci (#1628): řádek v Účtu a pruh v ochranné lhůtě. Kartu, podpis a obnovení dělá server (#323). */

beforeEach(() => {
  resetNativeSystem();
  onlineManager.setOnline(true);
});
afterEach(async () => {
  await unmountAll();
  vi.useRealTimers();
});

const COMPANY = me.companies[0]!.id;
const PATH = `/companies/${COMPANY}/account-deletion`;
/** Poledne, ať den nezávisí na pásmu, ve kterém test běží. */
const pendingMe = { ...me, erase_at: '2027-01-22T12:00:00Z' };

type Reply = { status: number; body?: unknown } | 'network';

async function signedIn(reply: () => Reply, user: () => unknown = () => me) {
  const fake = fakeServices((request: Recorded) => {
    if (request.path === '/me') return { status: 200, body: user() };
    if (request.path === PATH) return reply();

    return { status: 404 };
  });
  provideServices(fake.services);
  await fake.services.session.signedIn('t-1');

  return fake;
}

const card = (id: string | null): Reply => ({ status: 200, body: { proposal_id: id } });
const posted = (requests: Recorded[]) => requests.filter(({ path }) => path === PATH);

async function row(reply: () => Reply, user?: () => unknown) {
  const fake = await signedIn(reply, user);
  const screen = await renderNative(
    <QueryClientProvider client={createQueryClient()}>
      <DeleteAccountAction companyId={COMPANY} />
    </QueryClientProvider>,
  );

  return { ...fake, screen };
}

async function strip(reply: () => Reply, user: () => unknown = () => pendingMe, focused = true) {
  const fake = await signedIn(reply, user);
  const onCard = vi.fn();
  const screen = await renderNative(
    <QueryClientProvider client={createQueryClient()}>
      <AccountDeletionStrip companyId={COMPANY} focused={focused} onCard={onCard} />
    </QueryClientProvider>,
  );

  return { ...fake, screen, onCard };
}

it.each([
  [texts.withExport, true],
  [texts.withoutExport, false],
])('„Smazat účet“ se nejdřív zeptá na data; „%s“ otevře kartu a vrátí do rozhovoru', async (choice, withExport) => {
  const { screen, server } = await row(() => card('p-1'));

  await tap(buttonNamed(screen, texts.action));
  expect(textsOf(screen)).toEqual(expect.arrayContaining([texts.exportTitle, texts.exportLead]));
  expect(posted(server.requests)).toEqual([]);

  await tap(buttonNamed(screen, choice));
  await settle();

  expect(posted(server.requests).map(({ method, body }) => [method, body])).toEqual([['POST', { with_export: withExport }]]);
  expect(posted(server.requests)[0]?.headers.get('Idempotency-Key')).toBeTruthy();
  expect(nativeSystem.navigations).toEqual([{ method: 'dismissTo', href: '/' }]);
  expect(byType(screen, 'Modal')).toHaveLength(0);
});

it('„Zrušit“ nic nepošle', async () => {
  const { screen, server } = await row(() => card('p-1'));

  await tap(buttonNamed(screen, texts.action));
  await tap(buttonNamed(screen, texts.cancel));

  expect(posted(server.requests)).toEqual([]);
  expect(byType(screen, 'Modal')).toHaveLength(0);
});

it('když se data teprve připravují, řekne to a zůstane v Účtu', async () => {
  const { screen } = await row(() => card(null));

  await tap(buttonNamed(screen, texts.action));
  await tap(buttonNamed(screen, texts.withExport));
  await settle();

  expect(textsOf(screen)).toContain(texts.preparing);
  expect(nativeSystem.navigations).toEqual([]);

  await tap(buttonNamed(screen, texts.close));
  expect(byType(screen, 'Modal')).toHaveLength(0);
});

it('odmítnutí serveru ukáže v listu; výpadek opakuje se stejným klíčem, jiná volba s novým', async () => {
  let reply: Reply = 'network';
  const { screen, server } = await row(() => reply);

  await tap(buttonNamed(screen, texts.action));
  await tap(buttonNamed(screen, texts.withExport));
  await settle();
  expect(textsOf(screen)).toContain(networkFailure.message);

  reply = { status: 422, body: { code: 'export_not_started', message: 'Data teď připravit nejde.' } };
  await tap(buttonNamed(screen, texts.withExport));
  await settle();
  expect(textsOf(screen)).toContain('Data teď připravit nejde.');

  await tap(buttonNamed(screen, texts.withoutExport));
  await settle();

  const keys = posted(server.requests).map(({ headers }) => headers.get('Idempotency-Key'));
  expect(keys[1]).toBe(keys[0]);
  expect(keys[2]).not.toBe(keys[1]);
  expect(nativeSystem.navigations).toEqual([]);
});

it('bez signálu volby nejdou ťuknout', async () => {
  const { screen } = await row(() => card('p-1'));

  await tap(buttonNamed(screen, texts.action));
  await act(async () => onlineManager.setOnline(false));

  expect(textsOf(screen)).toContain(networkFailure.message);
  expect([texts.withExport, texts.withoutExport].map((label) => buttonNamed(screen, label)?.props.disabled)).toEqual([true, true]);
});

it('u účtu ke smazání řádek „Smazat účet“ není', async () => {
  const { screen } = await row(() => card('p-1'), () => pendingMe);

  expect(buttonNamed(screen, texts.action)).toBeUndefined();
});

it('mimo lhůtu pruh není', async () => {
  const { screen } = await strip(() => card('p-1'), () => me);

  expect(textsOf(screen)).toEqual([]);
});

it('v lhůtě řekne den smazání a „Obnovit účet“ otevře kartu bez exportu', async () => {
  const { screen, server, onCard } = await strip(() => card('p-2'));

  expect(textsOf(screen)).toContain('Účet se smaže dne 22. ledna.');

  await tap(buttonNamed(screen, texts.restore));
  await settle();

  expect(posted(server.requests).map(({ body }) => body)).toEqual([{ with_export: false }]);
  expect(onCard).toHaveBeenCalledWith('p-2');
});

it('na zastaralém pruhu účtu, který už obnovený je, „Obnovit účet“ nic nepošle', async () => {
  let user = pendingMe as unknown;
  const { screen, server, onCard } = await strip(() => card('p-2'), () => user);

  user = me;
  await tap(buttonNamed(screen, texts.restore));
  await settle();

  expect(posted(server.requests)).toEqual([]);
  expect(onCard).not.toHaveBeenCalled();
  expect(textsOf(screen)).toEqual([]);
});

it('bez signálu „Obnovit účet“ nejde ťuknout', async () => {
  const { screen } = await strip(() => card('p-2'));

  await act(async () => onlineManager.setOnline(false));

  expect(buttonNamed(screen, texts.restore)?.props.disabled).toBe(true);
});

it('po lhůtě pruh ukáže, proč obnovit nejde', async () => {
  const { screen, onCard } = await strip(() => ({ status: 422, body: { code: 'account_restore_too_late', message: 'Účet už obnovit nejde, lhůta skončila.' } }));

  await tap(buttonNamed(screen, texts.restore));
  await settle();

  expect(textsOf(screen)).toContain('Účet už obnovit nejde, lhůta skončila.');
  expect(onCard).not.toHaveBeenCalled();
});

it('v lhůtě čte /me, dokud je rozhovor vidět, a po obnovení pruh zmizí', async () => {
  vi.useFakeTimers({ toFake: ['setInterval', 'clearInterval'] });
  let user = pendingMe as unknown;
  const { screen } = await strip(() => card('p-2'), () => user);

  user = me;
  await act(async () => vi.advanceTimersByTime(PENDING_REFRESH_MS));
  await settle();

  expect(textsOf(screen)).toEqual([]);
});

it('překrytý rozhovor /me nečte', async () => {
  vi.useFakeTimers({ toFake: ['setInterval', 'clearInterval'] });
  const { server } = await strip(() => card('p-2'), () => pendingMe, false);

  await act(async () => vi.advanceTimersByTime(PENDING_REFRESH_MS * 3));
  await settle();

  expect(server.requests.filter(({ path }) => path === '/me')).toHaveLength(1);
});
