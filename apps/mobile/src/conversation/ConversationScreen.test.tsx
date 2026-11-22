import { act } from 'react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { COMPANY, DAY_PATH, entry, open, page, requests, SEEN_PATH, settle, typeAndSend } from '@/testSupport/conversationScreen';
import { nativeSystem, resetNativeSystem, setAppState } from '@/testSupport/nativeMock';
import { byLabel, byType, tap, textsOf, unmountAll } from '@/testSupport/renderNative';
import { layOut } from '@/testSupport/roomScreen';
import { blockSamples } from './blocks/stories/blockSamples';
import type { ConversationEntry } from './conversationSource';
import { SEEN_AFTER_MS } from './seen/useReportSeen';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

beforeEach(() => {
  resetNativeSystem();
});
afterEach(async () => {
  await unmountAll();
});

it('pod lištou „nejsi online“ klávesnice počítá s odsunem obrazovky', async () => {
  nativeSystem.screenTop = 46;
  const { screen } = await open(() => ({ status: 200, body: page([]) }));

  expect(byType(screen, 'KeyboardAvoidingView')[0]?.props.keyboardVerticalOffset).toBe(46);
});

it('ukáže větu o změnách a záznamy dne, záznam bez textu obrazovku neshodí', async () => {
  const { screen } = await open(() => ({
    status: 200,
    body: page([entry(1, 'tradesman', 'Co mám dnes?'), entry(2, 'assistant', null), entry(3, 'assistant', 'Dnes máš zaměření v 10:00.')]),
  }));

  expect(textsOf(screen)).toEqual(expect.arrayContaining(['Od včera se nic nezměnilo.', 'Co mám dnes?', 'Dnes máš zaměření v 10:00.']));
});

it('blok kalendáře se ukáže jako karta pod větou Báry, v pořadí ze serveru: zpráva, blok, věta (#531)', async () => {
  const block = { ...entry(2, 'assistant', null, 'turn-1'), kind: 'block', block: blockSamples.day };
  const { screen } = await open(() => ({
    status: 200,
    body: page([entry(1, 'tradesman', 'Co mám zítra?'), block, entry(3, 'assistant', 'Zítra jsi do dvou u Svobody.', 'turn-1')]),
  }));
  const texts = textsOf(screen);

  expect(texts).toEqual(expect.arrayContaining(['Zítra jsi do dvou u Svobody.', 'Pátek 30. října', 'Svoboda · Bubenečská 12, Praha 6', '7:30']));
  expect(texts.indexOf('Zítra jsi do dvou u Svobody.')).toBeLessThan(texts.indexOf('Pátek 30. října'));
  await layOut(screen);
  expect(byLabel(screen, 'od 15:00 do 16:00, Horáková, Podlaha 2026, zaměření, návrh')).toBeDefined();
});

it('blok druhu, který aplikace nezná, obrazovku neshodí a přeskočí se', async () => {
  const unknown = { ...entry(2, 'assistant', null, 'turn-1'), kind: 'block', block: { type: 'something_new', slots: {} } } as unknown as ConversationEntry;
  const { screen } = await open(() => ({ status: 200, body: page([entry(1, 'assistant', 'Haló.'), unknown]) }));

  expect(textsOf(screen)).toContain('Haló.');
});

it('odeslaná zpráva se ukáže hned a pole se vyprázdní', async () => {
  const { screen, server } = await open((request) =>
    request.method === 'PUT' ? { status: 200, body: entry(1, 'tradesman', 'Co mám zítra?') } : { status: 200, body: page([]) },
  );

  await typeAndSend(screen, '  Co mám zítra?  ');

  const [sent] = requests(server, 'PUT', `/companies/${COMPANY}/conversation/messages/`);
  expect(sent?.path).toBe(`/companies/${COMPANY}/conversation/messages/uuid-1`);
  expect(sent?.body).toEqual({ text: 'Co mám zítra?' });
  expect(textsOf(screen)).toContain('Co mám zítra?');
  expect(byType(screen, 'TextInput')[0]?.props.value).toBe('');
});

it('prázdná zpráva se neposílá', async () => {
  const { screen, server } = await open(() => ({ status: 200, body: page([]) }));

  await act(async () => byType(screen, 'TextInput')[0]?.props.onChangeText('   '));
  await act(async () => byType(screen, 'AskBar')[0]?.props.onSend?.());
  await settle();

  expect(requests(server, 'PUT', `/companies/${COMPANY}/conversation/messages/`)).toEqual([]);
});

it('po výpadku se text vrátí do pole a další pokus nese stejné ID', async () => {
  let online = false;
  const { screen, server } = await open((request) => {
    if (request.method !== 'PUT') return { status: 200, body: page([]) };

    return online ? { status: 200, body: entry(1, 'tradesman', 'Pošli to') } : 'network';
  });

  await typeAndSend(screen, 'Pošli to');
  expect(byType(screen, 'TextInput')[0]?.props.value).toBe('Pošli to');
  expect(textsOf(screen)).toContain('Nepodařilo se spojit se serverem. Zkus to znovu.');

  online = true;
  await tap(byLabel(screen, 'Odeslat'));
  await settle();

  const sends = requests(server, 'PUT', `/companies/${COMPANY}/conversation/messages/`);
  expect(sends.map((request) => request.path)).toEqual([sends[0]?.path, sends[0]?.path]);
  expect(textsOf(screen)).not.toContain('Nepodařilo se spojit se serverem. Zkus to znovu.');
});

it('co řemeslník mezitím napsal, se s vráceným textem neztratí', async () => {
  let fail: () => void = () => undefined;
  const { screen } = await open((request) =>
    request.method === 'PUT' ? new Promise<'network'>((resolve) => (fail = () => resolve('network'))) : { status: 200, body: page([]) },
  );

  await typeAndSend(screen, 'První');
  await act(async () => byType(screen, 'TextInput')[0]?.props.onChangeText('Druhá'));
  await act(async () => fail());
  await settle();

  expect(byType(screen, 'TextInput')[0]?.props.value).toBe('První Druhá');
});

it('Minule hlásí až záznam, který zůstal na obrazovce, a jen jednou', async () => {
  const { screen, server } = await open((request) =>
    request.path === SEEN_PATH ? { status: 200, body: { seen_seq: 2 } } : { status: 200, body: page([entry(1, 'tradesman', 'A'), entry(2, 'assistant', 'B')]) },
  );
  const list = byType(screen, 'FlatList')[0];
  const viewable = { viewableItems: [{ item: { seq: 1 } }, { item: { seq: 2 } }, { item: {} }] };

  vi.useFakeTimers();
  await act(async () => list?.props.onViewableItemsChanged(viewable));
  expect(requests(server, 'PUT', SEEN_PATH)).toEqual([]);
  await act(async () => vi.advanceTimersByTime(SEEN_AFTER_MS));
  vi.useRealTimers();
  await settle();

  expect(requests(server, 'PUT', SEEN_PATH).map((request) => request.body)).toEqual([{ seq: 2 }]);

  vi.useFakeTimers();
  await act(async () => list?.props.onViewableItemsChanged(viewable));
  await act(async () => vi.advanceTimersByTime(SEEN_AFTER_MS));
  vi.useRealTimers();
  await settle();
  expect(requests(server, 'PUT', SEEN_PATH)).toHaveLength(1);
});

it('kdo aplikaci hned zavře, nic neviděl', async () => {
  const { screen, server } = await open(() => ({ status: 200, body: page([entry(1, 'assistant', 'A')]) }));
  const list = byType(screen, 'FlatList')[0];

  vi.useFakeTimers();
  await act(async () => list?.props.onViewableItemsChanged({ viewableItems: [{ item: { seq: 1 } }] }));
  await unmountAll();
  vi.advanceTimersByTime(SEEN_AFTER_MS);
  vi.useRealTimers();
  await new Promise((resolve) => setTimeout(resolve, 0));

  expect(requests(server, 'PUT', SEEN_PATH)).toEqual([]);
});

it('kdo do sekundy odejde z aplikace, nic neviděl', async () => {
  const { screen, server } = await open(() => ({ status: 200, body: page([entry(1, 'assistant', 'A')]) }));
  const list = byType(screen, 'FlatList')[0];

  vi.useFakeTimers();
  await act(async () => list?.props.onViewableItemsChanged({ viewableItems: [{ item: { seq: 1 } }] }));
  await act(async () => setAppState('background'));
  await act(async () => vi.advanceTimersByTime(SEEN_AFTER_MS));
  vi.useRealTimers();
  await settle();

  expect(requests(server, 'PUT', SEEN_PATH)).toEqual([]);
});

it('ťuknutí na předchozí den ho načte nad dnešek', async () => {
  const yesterday = page([entry(1, 'assistant', 'Včerejší věta.')], {
    date: '2026-11-05',
    changes: null,
  });
  const { screen, server } = await open((request) =>
    request.query.date === '2026-11-05'
      ? { status: 200, body: yesterday }
      : { status: 200, body: page([entry(2, 'assistant', 'Dnešní věta.')], { previous_day: { date: '2026-11-05', things: 1, line: 'čtvrtek · 1 věc' } }) },
  );

  const line = screen.queryAll((node) => node.props.accessibilityRole === 'button' && textsOf(node).includes('čtvrtek · 1 věc'))[0];
  await tap(line);
  await settle();

  expect(requests(server, 'GET', DAY_PATH).at(-1)?.query).toEqual({ date: '2026-11-05' });
  const texts = textsOf(screen);
  expect(texts.indexOf('Včerejší věta.')).toBeLessThan(texts.indexOf('Dnešní věta.'));
  expect(texts).not.toContain('čtvrtek · 1 věc');
});

it('když se rozhovor nenačte, ukáže chybu a jde to zkusit znovu', async () => {
  let online = false;
  const { screen } = await open(() => (online ? { status: 200, body: page([entry(1, 'assistant', 'Už to jde.')]) } : 'network'));

  expect(textsOf(screen)).toContain('Nepodařilo se spojit se serverem. Zkus to znovu.');

  online = true;
  await tap(screen.queryAll((node) => node.props.accessibilityRole === 'button' && textsOf(node).includes('Zkusit znovu'))[0]);
  await settle();

  expect(textsOf(screen)).toContain('Už to jde.');
  expect(textsOf(screen)).not.toContain('Nepodařilo se spojit se serverem. Zkus to znovu.');
});

it('při odchodu z obrazovky zavře stream', async () => {
  const { socket } = await open(() => ({ status: 200, body: page([]) }));
  expect(socket.companies).toEqual([COMPANY]);

  await unmountAll();

  expect(socket.closed).toBe(1);
});
