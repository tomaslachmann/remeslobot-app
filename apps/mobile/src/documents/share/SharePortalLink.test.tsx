import { onlineManager, QueryClientProvider } from '@tanstack/react-query';
import { act } from 'react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { networkFailure } from '@/api/rejection';
import { createQueryClient } from '@/query/createQueryClient';
import { settle } from '@/testSupport/conversationScreen';
import type { Recorded } from '@/testSupport/fakeServer';
import { fakeServices } from '@/testSupport/fakeServices';
import { nativeSystem, resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, renderNative, rerenderNative, tap, textsOf, unmountAll } from '@/testSupport/renderNative';
import { provideServices } from '@/testSupport/servicesMock';
import { SharePortalLink } from './SharePortalLink';
import { sharePortalLinkTexts } from './sharePortalLinkTexts';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

const COMPANY = '0192f0c1-7a3e-7000-8000-000000000001';
const RECORD = '0192f0c1-7a3e-7000-8000-0000000000d1';
const PATH = `/companies/${COMPANY}/portal-links`;
const URL = 'https://portal.example/p/abc123';
const SHARE = sharePortalLinkTexts.share;

beforeEach(() => resetNativeSystem());
afterEach(async () => {
  await act(async () => onlineManager.setOnline(true));
  await unmountAll();
});

type Handler = Parameters<typeof fakeServices>[0];

const view = (recordId: string) => (
  <QueryClientProvider client={queryClient}>
    <SharePortalLink companyId={COMPANY} recordId={recordId} />
  </QueryClientProvider>
);
const queryClient = createQueryClient();

async function shareWith(handler: Handler) {
  const fake = fakeServices(handler);
  fake.server.setToken('device-token');
  provideServices(fake.services);
  const screen = await renderNative(view(RECORD));

  return { ...fake, screen };
}

const issued = { status: 200, body: { url: URL } };

it('ťuknutí vydá odkaz k dokladu s novým klíčem a předá ho systémovému sdílení', async () => {
  const { screen, server, links } = await shareWith(() => issued);

  await tap(buttonNamed(screen, SHARE));
  await settle();

  expect(server.requests.map((request) => [request.method, request.path])).toEqual([['POST', PATH]]);
  expect(server.requests[0]?.headers.get('Authorization')).toBe('Bearer device-token');
  expect(server.requests[0]?.headers.get('Idempotency-Key')).toMatch(/\S/);
  expect(server.requests[0]?.body).toEqual({ record_id: RECORD });
  expect(links.shared).toEqual([URL]);
  expect(textsOf(screen)).toEqual([SHARE]);
});

it('tlačítko má popisek a nápovědu pro čtečku', async () => {
  const { screen } = await shareWith(() => issued);
  const button = buttonNamed(screen, SHARE);

  expect(button?.props.accessibilityRole).toBe('button');
  expect(button?.props.accessibilityLabel).toBe(SHARE);
  expect(button?.props.accessibilityHint).toBe(sharePortalLinkTexts.shareHint);
});

it('každé ťuknutí po odpovědi je nová akce s novým klíčem', async () => {
  const { screen, server, links } = await shareWith(() => issued);

  await tap(buttonNamed(screen, SHARE));
  await settle();
  await tap(buttonNamed(screen, SHARE));
  await settle();

  const [first, second] = server.requests;
  expect(first?.headers.get('Idempotency-Key')).not.toBe(second?.headers.get('Idempotency-Key'));
  expect(links.shared).toEqual([URL, URL]);
});

it('odmítnutí serveru ukáže jeho text a nic se nesdílí', async () => {
  const message = 'Odkaz do portálu by zákazníkovi už nic neukázal: zakázka skončila před víc než 90 dny.';
  const { screen, links } = await shareWith(() => ({ status: 422, body: { code: 'portal_link_expired', message } }));

  await tap(buttonNamed(screen, SHARE));
  await settle();

  expect(links.shared).toEqual([]);
  expect(textsOf(screen)).toEqual([SHARE, message]);
  expect(nativeSystem.announcements).toEqual([message]);
});

it('bez sítě čitelná chyba a další ťuknutí je tatáž akce se stejným klíčem', async () => {
  let online = false;
  const { screen, server, links } = await shareWith(() => (online ? issued : 'network'));

  await tap(buttonNamed(screen, SHARE));
  await settle();
  expect(textsOf(screen)).toEqual([SHARE, networkFailure.message]);
  expect(links.shared).toEqual([]);

  online = true;
  await tap(buttonNamed(screen, SHARE));
  await settle();

  const [first, second] = server.requests;
  expect(first?.headers.get('Idempotency-Key')).toBe(second?.headers.get('Idempotency-Key'));
  expect(links.shared).toEqual([URL]);
  expect(textsOf(screen)).toEqual([SHARE]);
});

it('když telefon sdílení neotevře, řekne to čitelnou větou, ne textem nativní chyby', async () => {
  const { screen, links } = await shareWith(() => issued);
  links.share = async () => Promise.reject(Object.assign(new Error('ERR_UNAVAILABLE'), { code: 'ERR_UNAVAILABLE' }));

  await tap(buttonNamed(screen, SHARE));
  await settle();

  expect(textsOf(screen)).toEqual([SHARE, sharePortalLinkTexts.shareFailed]);
});

it('během vydávání tlačítko pracuje, čtečka ho slyší jako nedostupné a další ťuknutí nic nepošle', async () => {
  let release: (reply: typeof issued) => void = () => undefined;
  const { screen, server, links } = await shareWith((_request: Recorded) => new Promise((resolve) => (release = resolve)));

  await tap(buttonNamed(screen, SHARE));
  await settle();
  const button = buttonNamed(screen, SHARE);
  expect(button?.props.accessibilityState).toMatchObject({ busy: true, disabled: true });
  await tap(button);
  expect(server.requests).toHaveLength(1);

  release(issued);
  await settle();

  expect(links.shared).toEqual([URL]);
  expect(buttonNamed(screen, SHARE)?.props.accessibilityState).toMatchObject({ busy: false });
});

it('bez připojení tlačítko nejde ťuknout a nic se neposílá', async () => {
  const { screen, server } = await shareWith(() => issued);

  await act(async () => onlineManager.setOnline(false));
  await tap(buttonNamed(screen, SHARE));

  expect(buttonNamed(screen, SHARE)?.props.accessibilityState).toMatchObject({ disabled: true });
  expect(server.requests).toEqual([]);
});

it('jiný doklad na téže instanci je nová akce: klíč po výpadku sítě se nepřenese a stará chyba zmizí', async () => {
  let online = false;
  const { screen, server } = await shareWith(() => (online ? issued : 'network'));

  await tap(buttonNamed(screen, SHARE));
  await settle();
  expect(textsOf(screen)).toEqual([SHARE, networkFailure.message]);

  await rerenderNative(view('0192f0c1-7a3e-7000-8000-0000000000d2'));
  await settle();
  expect(textsOf(screen)).toEqual([SHARE]);

  online = true;
  await tap(buttonNamed(screen, SHARE));
  await settle();

  const [first, second] = server.requests;
  expect(first?.headers.get('Idempotency-Key')).not.toBe(second?.headers.get('Idempotency-Key'));
  expect(second?.body).toEqual({ record_id: '0192f0c1-7a3e-7000-8000-0000000000d2' });
});
