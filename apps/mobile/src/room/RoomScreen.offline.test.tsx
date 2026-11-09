import { onlineManager } from '@tanstack/react-query';
import { act } from 'react';
import { afterEach, expect, it, vi } from 'vitest';
import { networkFailure } from '@/api/rejection';
import { buttonNamed, tap, textsOf } from '@/testSupport/renderNative';
import { fullPage, heardMessages, history, message, messageRequests, openRoom as open, roomRequests, scrollTo, serveRoom as serve, setUpRoomScreen, settle } from '@/testSupport/roomScreen';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

setUpRoomScreen();
afterEach(() => onlineManager.setOnline(true));

const RETRY = 'Zkusit znovu';
const setOnline = async (online: boolean) => {
  await act(async () => onlineManager.setOnline(online));
  await settle();
};
const older = message('customer', 'sms', 'Starší zpráva', [3, 8, 0]);

it('bez signálu síťová chyba nad načtenými zprávami mlčí: řekne to lišta, zprávy zůstanou', async () => {
  serve(({ query }) => (query.before_id ? 'network' : { status: 200, body: { messages: fullPage } }));
  const screen = await open();
  await setOnline(false);

  await scrollTo(screen, 0);

  expect(textsOf(screen)).not.toContain(networkFailure.message);
  expect(buttonNamed(screen, RETRY)).toBeUndefined();
  expect(heardMessages(screen)).toHaveLength(50);
});

it('po připojení se neúspěšné čtení zkusí znovu, bez ťuknutí a bez probliknutí proužku', async () => {
  let release: (reply: { status: number; body?: unknown }) => void = () => undefined;
  let answer: 'network' | Promise<{ status: number; body?: unknown }> = 'network';
  const server = serve(({ query }) => (query.before_id ? answer : { status: 200, body: { messages: fullPage } }));
  const screen = await open();
  await setOnline(false);
  await scrollTo(screen, 0);

  answer = new Promise((resolve) => (release = resolve));
  await setOnline(true);

  expect(messageRequests(server).filter(({ query }) => query.before_id)).toHaveLength(2);
  expect(textsOf(screen)).not.toContain(networkFailure.message);

  await act(async () => release({ status: 200, body: { messages: [older] } }));
  await settle();

  expect(textsOf(screen)).not.toContain(networkFailure.message);
  expect(heardMessages(screen)).toHaveLength(51);
});

it('po připojení se otevřená místnost obnoví i bez spadlého čtení a zobrazené zprávy zůstanou', async () => {
  const fresh = message('customer', 'sms', 'Přišlo během výpadku', [4, 15, 30]);
  let messages = history;
  const server = serve(() => ({ status: 200, body: { messages } }));
  const screen = await open();
  await setOnline(false);
  const shown = heardMessages(screen).length;
  const reads = messageRequests(server).length;
  const headers = roomRequests(server).length;
  messages = [...history, fresh];

  await setOnline(true);

  expect(messageRequests(server)).toHaveLength(reads + 1);
  expect(roomRequests(server)).toHaveLength(headers + 1);
  expect(heardMessages(screen)).toHaveLength(shown + 1);
});

it('signál, který se vrátí během čtení: čtení spadlé na síti se jednou zopakuje, bez proužku', async () => {
  let release: (reply: 'network') => void = () => undefined;
  let answer: Promise<'network'> | { status: number; body: unknown } = new Promise((resolve) => (release = resolve));
  const server = serve(() => answer);
  const screen = await open();
  await setOnline(false);
  await setOnline(true);
  expect(messageRequests(server)).toHaveLength(1);

  const held = release;
  answer = { status: 200, body: { messages: fullPage } };
  await act(async () => held('network'));
  await settle();

  expect(messageRequests(server)).toHaveLength(2);
  expect(textsOf(screen)).not.toContain(networkFailure.message);
  expect(textsOf(screen)).toContain('Zpráva 50');
});

it('signál, který se vrátí během čtení: když spadne i opakování, další už není a proužek řekne proč', async () => {
  const waiting: ((reply: 'network') => void)[] = [];
  const server = serve(() => new Promise<'network'>((resolve) => waiting.push(resolve)));
  const screen = await open();
  await setOnline(false);
  await setOnline(true);

  await act(async () => waiting.shift()?.('network'));
  await settle();
  await act(async () => waiting.shift()?.('network'));
  await settle();

  expect(messageRequests(server)).toHaveLength(2);
  expect(textsOf(screen)).toContain(networkFailure.message);
});

it('signál, který se vrátí během čtení, které vyjde: nic se neopakuje', async () => {
  let release: (reply: { status: number; body: unknown }) => void = () => undefined;
  const server = serve(() => new Promise((resolve) => (release = resolve)));
  await open();
  await setOnline(false);
  await setOnline(true);

  await act(async () => release({ status: 200, body: { messages: fullPage } }));
  await settle();

  expect(messageRequests(server)).toHaveLength(1);
});

it('signál, který se vrátí během čtení, které server odmítne: chyba serveru výpadek není, nic se neopakuje', async () => {
  let release: (reply: { status: number }) => void = () => undefined;
  const server = serve(() => new Promise((resolve) => (release = resolve)));
  const screen = await open();
  await setOnline(false);
  await setOnline(true);

  await act(async () => release({ status: 500 }));
  await settle();

  expect(messageRequests(server)).toHaveLength(1);
  expect(textsOf(screen)).toContain('Něco se pokazilo na naší straně. Zkus to znovu.');
});

it('když po připojení spadne obnova zpráv, hlavička ani starší zprávy se už nezkouší', async () => {
  let down = false;
  const server = serve(({ query }) => (down || query.before_id ? 'network' : { status: 200, body: { messages: fullPage } }));
  const screen = await open();
  await setOnline(false);
  await scrollTo(screen, 0);
  const headers = roomRequests(server).length;
  const olderReads = messageRequests(server).filter(({ query }) => query.before_id).length;

  down = true;
  await setOnline(true);

  expect(roomRequests(server)).toHaveLength(headers);
  expect(messageRequests(server).filter(({ query }) => query.before_id)).toHaveLength(olderReads);
  expect(textsOf(screen)).toContain(networkFailure.message);
});

it('když selže i čtení po připojení, proužek řekne proč a jde to zkusit znovu', async () => {
  serve(({ query }) => (query.before_id ? 'network' : { status: 200, body: { messages: fullPage } }));
  const screen = await open();
  await setOnline(false);
  await scrollTo(screen, 0);

  await setOnline(true);

  expect(textsOf(screen)).toContain(networkFailure.message);
  expect(buttonNamed(screen, RETRY)).toBeDefined();
});

it('telefon je online a server nedostupný: lišta nesvítí, proužek řekne proč, ne „nejsi online“', async () => {
  serve(({ query }) => (query.before_id ? 'network' : { status: 200, body: { messages: fullPage } }));
  const screen = await open();

  await scrollTo(screen, 0);

  expect(textsOf(screen)).toContain(networkFailure.message);
  expect(textsOf(screen)).not.toContain('Nejsi online. Ukazuju poslední stav.');
  expect(buttonNamed(screen, RETRY)).toBeDefined();
});

it('bez signálu a bez načtených zpráv zůstane proužek i „Zkusit znovu“', async () => {
  serve(() => 'network');
  await act(async () => onlineManager.setOnline(false));
  const screen = await open();

  expect(textsOf(screen)).toContain(networkFailure.message);
  expect(buttonNamed(screen, RETRY)).toBeDefined();
});

it('chyba serveru bez signálu mlčet nemusí: lišta o ní neví', async () => {
  let fail = false;
  serve(({ query }) => (query.before_id && fail ? { status: 500 } : { status: 200, body: { messages: fullPage } }));
  const screen = await open();
  fail = true;
  await setOnline(false);

  await scrollTo(screen, 0);

  expect(textsOf(screen)).toContain('Něco se pokazilo na naší straně. Zkus to znovu.');
  await tap(buttonNamed(screen, RETRY));
});
