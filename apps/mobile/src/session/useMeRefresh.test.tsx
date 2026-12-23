import type { components } from '@remeslobot/contracts';
import { focusManager } from '@tanstack/react-query';
import { act } from 'react';
import { Text } from 'react-native';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import type { Connectivity } from '@/connectivity/networkConnectivity';
import { stepLogTexts } from '@/drawer/sections/stepLog/stepLogTexts';
import { AppQueryProvider } from '@/query/AppQueryProvider';
import { me } from '@/testSupport/fakeServer';
import { fakeServices } from '@/testSupport/fakeServices';
import { resetNativeSystem, setAppState } from '@/testSupport/nativeMock';
import { renderNative, textsOf, unmountAll } from '@/testSupport/renderNative';
import { provideServices } from '@/testSupport/servicesMock';
import { inGender } from '@/text/byGender';
import { useMeRefresh } from './useMeRefresh';
import { useReaderGender } from './useReaderGender';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('expo-network', () => ({}));
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

type Gender = components['schemas']['AccountGender'];

const network = { listener: (_online: boolean) => undefined as void };
const connectivity: Connectivity = {
  subscribe: (onChange) => {
    network.listener = onChange;

    return () => undefined;
  },
};

const settle = () => act(async () => void (await new Promise((resolve) => setTimeout(resolve, 0))));

/** Věta deníku kroků v rodě toho, kdo čte; jako v aplikaci ji drží session. */
function Reader() {
  useMeRefresh();

  return <Text>{inGender(stepLogTexts.proposal.declined, useReaderGender())}</Text>;
}

/** Přihlášená řemeslnice, jejíž účet má na serveru rod `gender.now`; `gender.failWith` simuluje chybu `/me`. */
async function signedIn(initial: Gender | null) {
  const gender = { now: initial, failWith: null as number | null };
  const { server, services } = fakeServices((request) => {
    if (request.path !== '/me') return { status: 404 };

    return gender.failWith === null ? { status: 200, body: { ...me, gender: gender.now } } : { status: gender.failWith };
  });
  await services.session.signedIn('t-1');
  provideServices(services);
  const screen = await renderNative(
    <AppQueryProvider connectivity={connectivity}>
      <Reader />
    </AppQueryProvider>,
  );
  await settle();

  return { gender, screen, session: services.session, meReads: () => server.requests.filter(({ path }) => path === '/me').length };
}

async function backToApp() {
  await act(async () => setAppState('background'));
  await act(async () => setAppState('active'));
  await settle();
}

beforeEach(() => {
  resetNativeSystem();
  focusManager.setFocused(undefined);
});
afterEach(unmountAll);

it('účet bez rodu: po návratu do popředí aplikace znovu načte /me a mluví v doplněném rodě (#992)', async () => {
  const { gender, screen, meReads } = await signedIn(null);
  expect(textsOf(screen)).toEqual(['zamítl jsi']);

  gender.now = 'female';
  await backToApp();

  expect(meReads()).toBe(2);
  expect(textsOf(screen)).toEqual(['zamítla jsi']);
});

it('po každém návratu do popředí se /me načte jen jednou, ne při každé události', async () => {
  const { meReads } = await signedIn(null);

  await backToApp();
  await act(async () => setAppState('active'));
  await settle();

  expect(meReads()).toBe(2);
});

it('po návratu signálu aplikace znovu načte /me, i když rod už má (#457)', async () => {
  const { meReads } = await signedIn('female');

  await act(async () => network.listener(false));
  await act(async () => network.listener(true));
  await settle();

  expect(meReads()).toBe(2);
});

it('bez signálu se nevolá: nepovedené /me by poslalo uživatele na obrazovku bez spojení', async () => {
  const { meReads } = await signedIn(null);
  await act(async () => network.listener(false));

  await backToApp();

  expect(meReads()).toBe(1);
});

it('výpadek serveru při návratu do popředí nechá uživatele přihlášeného a na obrazovce', async () => {
  const { gender, screen, session, meReads } = await signedIn(null);
  gender.failWith = 503;

  await backToApp();

  expect(meReads()).toBe(2);
  expect(session.getState().status).toBe('signedIn');
  expect(textsOf(screen)).toEqual(['zamítl jsi']);
});
