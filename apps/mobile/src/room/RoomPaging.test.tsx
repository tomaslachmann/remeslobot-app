import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { resetNativeSystem } from '../testSupport/nativeMock';
import { buttonNamed, tap, textsOf, unmountAll } from '../testSupport/renderNative';
import {
  bathroom,
  choose,
  fullPage,
  heardMessages,
  history,
  later,
  message,
  messageRequests,
  openRoom,
  roomNow,
  roomRequests,
  scrollTo,
  serveRoom,
  settle,
} from '../testSupport/roomScreen';

vi.mock('react-native', async () => (await import('../testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('../testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('../testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('../testSupport/nativeMock')).routerMock);
vi.mock('../ui/icon/Icon', async () => (await import('../testSupport/nativeMock')).iconMock);
vi.mock('../services/ServicesContext', async () => (await import('../testSupport/servicesMock')).servicesContextMock);

/*
 * Historie místnosti v čase (#183): zúžení, dočítání starších zpráv a chyby. Pozdní odpověď
 * staršího zúžení nic nepřepíše, starší se dočítají jen u horního okraje a jen jednou naráz.
 */

beforeEach(() => {
  resetNativeSystem();
  vi.useFakeTimers({ toFake: ['Date'] });
  vi.setSystemTime(roomNow);
});
afterEach(async () => {
  await unmountAll();
  vi.useRealTimers();
});

const older = message('customer', 'sms', 'Úplně první zpráva', [2, 7, 0]);
const page = (messages: readonly unknown[]) => ({ status: 200, body: { messages } });

it('pozdní odpověď dřívějšího zúžení nepřepíše zprávy zakázky, která je zvolená teď', async () => {
  const floorReply = later<ReturnType<typeof page>>();
  serveRoom(({ query }) => (query.job_id === undefined ? page(history) : query.job_id === bathroom ? page(history.filter((each) => each.job_id === bathroom)) : floorReply.promise));
  const screen = await openRoom();

  await choose(screen, 'Podlaha 2026');
  await choose(screen, 'Koupelna 2024');
  floorReply.release(page(history.filter((each) => each.job_id !== bathroom)));
  await settle();

  expect(heardMessages(screen)).toEqual(['Jana Horáková, e-mail, dnes 15:20: A dala by se udělat i dlažba v koupelně?']);
  expect(textsOf(screen)).toContain('Místnost · zúženo na Koupelna 2024');
});

it('zúžení hlavičku místnosti znovu nečte', async () => {
  const server = serveRoom();
  const screen = await openRoom();

  await choose(screen, 'Podlaha 2026');
  await choose(screen, 'Koupelna 2024');

  expect(roomRequests(server)).toHaveLength(1);
  expect(messageRequests(server)).toHaveLength(3);
});

it('po kratší než plné stránce starších zpráv další posun nahoru už nic nenačte', async () => {
  const server = serveRoom(({ query }) => page(query.before_id ? [older] : fullPage));
  const screen = await openRoom();

  await scrollTo(screen, 0);
  await scrollTo(screen, 0);

  expect(messageRequests(server).map((request) => request.query.before_id)).toEqual([undefined, fullPage[0]?.id]);
  expect(heardMessages(screen)).toHaveLength(51);
});

it('posun uprostřed historie starší zprávy nedočítá', async () => {
  const server = serveRoom(() => page(fullPage));
  const screen = await openRoom();

  await scrollTo(screen, 1500);

  expect(messageRequests(server)).toHaveLength(1);
});

it('dva posuny nahoru během načítání pošlou jediný požadavek na starší zprávy', async () => {
  const olderReply = later<ReturnType<typeof page>>();
  const server = serveRoom(({ query }) => (query.before_id ? olderReply.promise : page(fullPage)));
  const screen = await openRoom();

  await scrollTo(screen, 0);
  await scrollTo(screen, 10);
  olderReply.release(page([older]));
  await settle();

  expect(messageRequests(server).filter((request) => request.query.before_id)).toHaveLength(1);
  expect(heardMessages(screen)).toHaveLength(51);
});

it('chyba serveru u starších zpráv řekne, co se stalo, a „Zkusit znovu“ je dočte bez ztráty načtených', async () => {
  let fail = true;
  const server = serveRoom(({ query }) => (query.before_id ? (fail ? { status: 500 } : page([older])) : page(fullPage)));
  const screen = await openRoom();

  await scrollTo(screen, 0);

  expect(textsOf(screen)).toContain('Něco se pokazilo na naší straně. Zkus to znovu.');
  expect(textsOf(screen)).not.toContain('Nejsi online. Ukazuju poslední stav.');
  expect(heardMessages(screen)).toHaveLength(50);

  fail = false;
  await tap(buttonNamed(screen, 'Zkusit znovu'));
  await settle();

  expect(messageRequests(server).map((request) => request.query.before_id)).toEqual([undefined, fullPage[0]?.id, fullPage[0]?.id]);
  expect(heardMessages(screen)).toHaveLength(51);
  expect(heardMessages(screen)[0]).toBe('Jana Horáková, SMS, po 7:00: Úplně první zpráva');
});
