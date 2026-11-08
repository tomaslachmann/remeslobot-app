import { act } from 'react';
import { expect, it, vi } from 'vitest';
import { listGeometry } from '@/testSupport/flatListMock';
import { keyboardDidHide, keyboardDidShow, nativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, byType, renderNative, tap, textsOf } from '@/testSupport/renderNative';
import { fullPage, heardMessages, later, layOut, openRoom as open, radio, room, roomRequests, scrollTo, settle, setUpRoomScreen } from '@/testSupport/roomScreen';
import { field, keyOf, listOf, queued, type Reply, sendButton as send, serveWriting as serve, type, typed, undoButton, writeAndSend, writes } from '@/testSupport/roomWriting';
import { useStartAtNewest } from './messages/scroll/useStartAtNewest';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

setUpRoomScreen();

it('odešle text beze změny (i s mezerami) kanálem místnosti a pole se vyprázdní', async () => {
  const server = serve();
  const screen = await open();

  await writeAndSend(screen, '  Budu tam v 8,\nzvoním dvakrát. ');

  expect(writes(server).map((request) => request.body)).toEqual([{ text: '  Budu tam v 8,\nzvoním dvakrát. ', channel: 'sms' }]);
  expect(typed(screen)).toBe('');
  expect(heardMessages(screen).at(-1)).toContain('Čeká na odeslání');
  expect(textsOf(screen)).toContain('Odejde přesně takhle, pod tvým jménem, přes SMS. Minutu to půjde vrátit.');
});

it('prázdný text ani samé mezery odeslat nejde, tlačítko je vypnuté', async () => {
  const server = serve();
  const screen = await open();

  expect(send(screen)?.props.accessibilityState).toEqual({ disabled: true });
  await type(screen, '   \n ');
  expect(send(screen)?.props.disabled).toBe(true);
  await tap(send(screen));
  await settle();

  expect(writes(server)).toHaveLength(0);
});

it('dvojí klepnutí pošle zprávu jednou a během odesílání je tlačítko i pole vypnuté', async () => {
  const reply = later<Reply>();
  const server = serve({ write: () => reply.promise });
  const screen = await open();
  await type(screen, 'Budu tam v 8.');
  const button = send(screen);

  await act(async () => {
    button?.props.onPress();
    button?.props.onPress();
  });
  await settle();

  expect(writes(server)).toHaveLength(1);
  expect(send(screen)?.props.accessibilityState).toEqual({ disabled: true });

  reply.release({ status: 201, body: queued('Budu tam v 8.') });
  await settle();
  expect(typed(screen)).toBe('');
});

it('pole zůstává během odesílání editovatelné (klávesnice se nezavře) a co se připsalo, zůstane', async () => {
  const reply = later<Reply>();
  serve({ write: () => reply.promise });
  const screen = await open();
  await type(screen, 'Budu tam v 8.');
  await tap(send(screen));
  await settle();

  expect(field(screen)?.props.editable).not.toBe(false);
  await type(screen, 'Budu tam v 8. A ještě');
  reply.release({ status: 201, body: queued('Budu tam v 8.') });
  await settle();

  expect(typed(screen)).toBe(' A ještě');
});

it('bez spojení text zůstane, uživatel chybu vidí a opakování nese stejný klíč', async () => {
  const replies: Reply[] = ['network', { status: 201, body: queued('Budu tam v 8.') }];
  const server = serve({ write: () => replies.shift() ?? 'network' });
  const screen = await open();

  await writeAndSend(screen, 'Budu tam v 8.');

  expect(typed(screen)).toBe('Budu tam v 8.');
  expect(textsOf(screen)).toContain('Nepodařilo se spojit se serverem. Zkus to znovu.');
  expect(nativeSystem.announcements).toContain('Nepodařilo se spojit se serverem. Zkus to znovu.');

  await tap(send(screen));
  await settle();

  const [first, second] = writes(server);
  expect(second).toBeDefined();
  expect(keyOf(second)).toBe(keyOf(first));
  expect(typed(screen)).toBe('');
  expect(textsOf(screen)).not.toContain('Nepodařilo se spojit se serverem. Zkus to znovu.');
});

it('opakování po výpadku, které server už provedl, zprávu v historii nezdvojí', async () => {
  const answer = queued('Budu tam v 8.');
  const replies: Reply[] = ['network', { status: 201, body: answer }, { status: 201, body: answer }];
  serve({ write: () => replies.shift() ?? 'network' });
  const screen = await open();

  await writeAndSend(screen, 'Budu tam v 8.');
  await tap(send(screen));
  await settle();
  await type(screen, 'Budu tam v 8.');
  await tap(send(screen));
  await settle();

  expect(heardMessages(screen).filter((heard) => heard.includes('Budu tam v 8.'))).toHaveLength(1);
});

it('změna textu po výpadku je nová akce s novým klíčem', async () => {
  const replies: Reply[] = ['network', { status: 201, body: queued('Budu tam v 9.') }];
  const server = serve({ write: () => replies.shift() ?? 'network' });
  const screen = await open();

  await writeAndSend(screen, 'Budu tam v 8.');
  await writeAndSend(screen, 'Budu tam v 9.');

  const [first, second] = writes(server);
  expect(keyOf(second)).not.toBe(keyOf(first));
});

it('odmítnutí serveru ukáže jeho text, text zůstane a další pokus má nový klíč', async () => {
  const replies: Reply[] = [{ status: 422, body: { code: 'unreachable_channel', message: 'Kanálem sms teď zprávu zákazníkovi doručit nejde.' } }, { status: 201, body: queued('Budu tam v 8.') }];
  const server = serve({ write: () => replies.shift() ?? 'network' });
  const screen = await open();

  await writeAndSend(screen, 'Budu tam v 8.');

  expect(textsOf(screen)).toContain('Kanálem sms teď zprávu zákazníkovi doručit nejde.');
  expect(typed(screen)).toBe('Budu tam v 8.');

  await tap(send(screen));
  await settle();
  const [first, second] = writes(server);
  expect(keyOf(second)).not.toBe(keyOf(first));
});

it('výchozí je kanál, kudy zákazník psal naposledy, a volba jde do požadavku; jiné kanály než z API nenabídne', async () => {
  const server = serve({ shownRoom: { ...room, channels: ['sms', 'email', 'carrier-pigeon'], reply_channel: 'sms' } });
  const screen = await open();

  await tap(buttonNamed(screen, 'Kanál: SMS'));
  expect(radio(screen, 'SMS')?.props.accessibilityState).toEqual({ checked: true, disabled: false });
  expect(radio(screen, 'výloha')).toBeUndefined();
  expect(textsOf(screen)).not.toContain('carrier-pigeon');
  await tap(radio(screen, 'e-mail'));
  expect(radio(screen, 'e-mail')).toBeUndefined();
  expect(textsOf(screen)).toContain('Odejde přesně takhle, pod tvým jménem, e-mailem. Minutu to půjde vrátit.');

  await writeAndSend(screen, 'Pošlu nabídku.');

  expect(writes(server).map((request) => request.body)).toEqual([{ text: 'Pošlu nabídku.', channel: 'email' }]);
});

it('bez výchozího kanálu nic nepředvybere a odeslat jde až po volbě', async () => {
  const server = serve({ shownRoom: { ...room, channels: ['sms', 'email'], reply_channel: null } });
  const screen = await open();

  await type(screen, 'Dobrý den.');
  expect(send(screen)?.props.disabled).toBe(true);
  expect(textsOf(screen)).toContain('Vyber, kudy to má odejít.');
  await tap(send(screen));
  expect(writes(server)).toHaveLength(0);

  await tap(buttonNamed(screen, 'Vyber kanál'));
  await tap(radio(screen, 'SMS'));
  await tap(send(screen));
  await settle();

  expect(writes(server).map((request) => request.body)).toEqual([{ text: 'Dobrý den.', channel: 'sms' }]);
});

it('jediný kanál je jen popisek, přepínat není co', async () => {
  serve();
  const screen = await open();

  expect(textsOf(screen)).toContain('SMS');
  expect(buttonNamed(screen, 'Kanál: SMS')).toBeUndefined();
});

it.each([
  { person: room.person, line: 'Horákové teď nemám jak napsat, nemám na to kontakt.' },
  { person: null, line: 'Sem teď nemám jak napsat, nemám na to kontakt.' },
])('bez kanálu neodešle a řekne proč: $line', async ({ person, line }) => {
  serve({ shownRoom: { ...room, person, channels: [], reply_channel: null } });
  const screen = await open();

  expect(textsOf(screen)).toContain(line);
  expect(field(screen)).toBeUndefined();
  expect(send(screen)).toBeUndefined();
});

it('otevřená klávesnice nechá toho, kdo stál dole, u nejnovější zprávy', async () => {
  serve();
  const screen = await open();
  const before = nativeSystem.scrollsToEnd;

  await act(async () => byType(screen, 'FlatList')[0]?.props.onLayout({ nativeEvent: { layout: { x: 0, y: 0, width: listGeometry.width, height: listGeometry.viewport - 300 } } }));

  expect(nativeSystem.scrollsToEnd).toBe(before + 1);
});

const failedThenSent = (...replies: Reply[]) => () => replies.shift() ?? 'network';
const twoChannels = { ...room, channels: ['sms', 'email'], reply_channel: 'sms' };

async function switchChannel(screen: Awaited<ReturnType<typeof open>>, from: string, to: string) {
  await tap(buttonNamed(screen, `Kanál: ${from}`));
  await tap(radio(screen, to));
}

it('po 5xx text zůstane a opakování nese stejný klíč', async () => {
  const server = serve({ write: failedThenSent({ status: 503 }, { status: 201, body: queued('Budu tam v 8.') }) });
  const screen = await open();

  await writeAndSend(screen, 'Budu tam v 8.');
  expect(typed(screen)).toBe('Budu tam v 8.');
  await tap(send(screen));
  await settle();

  const [first, second] = writes(server);
  expect(second).toBeDefined();
  expect(keyOf(second)).toBe(keyOf(first));
});

it('stejný obsah po výpadku je stejný klíč, i když se text změnil a vrátil nebo kanál přepnul tam a zpět', async () => {
  const server = serve({ write: failedThenSent('network', 'network', { status: 201, body: queued('Budu tam v 8.') }), shownRoom: twoChannels });
  const screen = await open();

  await writeAndSend(screen, 'Budu tam v 8.');
  await type(screen, 'Budu tam v 8.!');
  await type(screen, 'Budu tam v 8.');
  await tap(send(screen));
  await settle();
  await switchChannel(screen, 'SMS', 'e-mail');
  await switchChannel(screen, 'e-mail', 'SMS');
  await tap(send(screen));
  await settle();

  const keys = writes(server).map(keyOf);
  expect(keys).toHaveLength(3);
  expect(new Set(keys).size).toBe(1);
});

it('změna kanálu po výpadku je nová akce s novým klíčem', async () => {
  const server = serve({ write: failedThenSent('network', { status: 201, body: queued('Budu tam v 8.', 'email') }), shownRoom: twoChannels });
  const screen = await open();

  await writeAndSend(screen, 'Budu tam v 8.');
  await switchChannel(screen, 'SMS', 'e-mail');
  await tap(send(screen));
  await settle();

  const [first, second] = writes(server);
  expect(second?.body).toEqual({ text: 'Budu tam v 8.', channel: 'email' });
  expect(keyOf(second)).not.toBe(keyOf(first));
});

it('když se odpověď ztratí a server zprávu zařadil, historie ji po chybě ukáže i s Vrátit', async () => {
  const onServer = queued('Budu tam v 8.');
  let accepted = false;
  serve({
    write: () => {
      accepted = true;

      return 'network';
    },
    list: () => ({ status: 200, body: { messages: accepted ? [onServer] : [] } }),
  });
  const screen = await open();

  await writeAndSend(screen, 'Budu tam v 8.');

  expect(heardMessages(screen)).toHaveLength(1);
  expect(undoButton(screen)).toBeDefined();
  expect(typed(screen)).toBe('Budu tam v 8.');
});

it('po unreachable_channel se nabídka načte znovu; zmizelý kanál se ničím nenahradí a řemeslník zvolí', async () => {
  let shownRoom = twoChannels;
  const server = serve({
    write: () => {
      shownRoom = { ...room, channels: ['email'], reply_channel: 'email' };

      return { status: 422, body: { code: 'unreachable_channel', message: 'Kanálem sms teď zprávu zákazníkovi doručit nejde.' } };
    },
    shownRoom: () => shownRoom,
  });
  const screen = await open();

  await writeAndSend(screen, 'Budu tam v 8.');

  expect(roomRequests(server)).toHaveLength(2);
  expect(textsOf(screen)).toContain('Vyber, kudy to má odejít.');
  expect(send(screen)?.props.disabled).toBe(true);
  expect(typed(screen)).toBe('Budu tam v 8.');
  await tap(buttonNamed(screen, 'Vyber kanál'));
  await tap(radio(screen, 'e-mail'));
  expect(send(screen)?.props.disabled).toBe(false);
});

it('po vlastním odeslání seznam sjede dolů, i když řemeslník odjel nahoru', async () => {
  serve({ list: listOf(...fullPage) });
  const screen = await open();
  await scrollTo(screen, 1500);
  const before = nativeSystem.scrollsToEnd;

  await type(screen, 'Budu tam v 8.');
  await tap(send(screen));
  await settle();

  expect(nativeSystem.scrollsToEnd).toBeGreaterThan(before);
});

it('během odesílání zpětná pilulka nikam nevede, aby se neúspěch neztratil', async () => {
  const reply = later<Reply>();
  serve({ write: () => reply.promise });
  const screen = await open();
  await type(screen, 'Budu tam v 8.');
  await tap(send(screen));
  await settle();

  await tap(buttonNamed(screen, 'Zpět k Báře'));
  expect(nativeSystem.navigations).toEqual([]);
  expect(textsOf(screen)).toContain('Ještě to odesílám, chvilku počkej.');

  reply.release('network');
  await settle();
  expect(textsOf(screen)).not.toContain('Ještě to odesílám, chvilku počkej.');
  expect(textsOf(screen)).toContain('Nepodařilo se spojit se serverem. Zkus to znovu.');
  await tap(buttonNamed(screen, 'Zpět k Báře'));
  expect(nativeSystem.navigations).toEqual([{ method: 'back' }]);
});

it('po úspěšném odeslání věta „ještě to odesílám“ zmizí', async () => {
  const reply = later<Reply>();
  serve({ write: () => reply.promise });
  const screen = await open();
  await type(screen, 'Budu tam v 8.');
  await tap(send(screen));
  await settle();
  await tap(buttonNamed(screen, 'Zpět k Báře'));

  reply.release({ status: 201, body: queued('Budu tam v 8.') });
  await settle();

  expect(textsOf(screen)).not.toContain('Ještě to odesílám, chvilku počkej.');
});

async function shrinkViewport(screen: Awaited<ReturnType<typeof open>>) {
  await act(async () => byType(screen, 'FlatList')[0]?.props.onLayout({ nativeEvent: { layout: { x: 0, y: 0, width: listGeometry.width, height: listGeometry.viewport - 300 } } }));
}

it('krátký seznam, který se vešel, po dojetí klávesnice sjede k nejnovější zprávě a jen jednou', async () => {
  serve();
  const screen = await open();
  await layOut(screen, 300);
  await shrinkViewport(screen);
  const before = nativeSystem.scrollsToEnd;

  await act(async () => keyboardDidShow());
  expect(nativeSystem.scrollsToEnd).toBe(before + 1);

  await act(async () => keyboardDidShow());
  expect(nativeSystem.scrollsToEnd).toBe(before + 1);
});

it('kdo odjel nahoru, toho klávesnice dolů nestrhne', async () => {
  serve({ list: listOf(...fullPage) });
  const screen = await open();
  await scrollTo(screen, 1500);
  const before = nativeSystem.scrollsToEnd;

  await shrinkViewport(screen);
  await act(async () => keyboardDidShow());

  expect(nativeSystem.scrollsToEnd).toBe(before);
});

async function growViewport(screen: Awaited<ReturnType<typeof open>>) {
  await act(async () => byType(screen, 'FlatList')[0]?.props.onLayout({ nativeEvent: { layout: { x: 0, y: 0, width: listGeometry.width, height: listGeometry.viewport } } }));
}

it('zmenšení z minulého otevření klávesnice (Android) při dalším otevření seznamem nehne', async () => {
  serve();
  const screen = await open();

  await act(async () => keyboardDidShow());
  await shrinkViewport(screen);
  await act(async () => keyboardDidHide());
  await growViewport(screen);
  const before = nativeSystem.scrollsToEnd;
  await act(async () => keyboardDidShow());

  expect(nativeSystem.scrollsToEnd).toBe(before);
});

it('kdo odjel nahoru, než klávesnice dojela, toho to dolů nestrhne', async () => {
  serve({ list: listOf(...fullPage) });
  const screen = await open();

  await shrinkViewport(screen);
  await act(async () => byType(screen, 'FlatList')[0]?.props.onScrollBeginDrag());
  await scrollTo(screen, 1500);
  const before = nativeSystem.scrollsToEnd;
  await act(async () => keyboardDidShow());

  expect(nativeSystem.scrollsToEnd).toBe(before);
});

it('posun z animace klávesnice bez gesta krátký seznam nezastaví, po dojetí sjede k nejnovější zprávě', async () => {
  serve();
  const screen = await open();
  await layOut(screen, 300);

  await shrinkViewport(screen);
  await scrollTo(screen, 0);
  const before = nativeSystem.scrollsToEnd;
  await act(async () => keyboardDidShow());

  expect(nativeSystem.scrollsToEnd).toBe(before + 1);
});

it('seznam, do kterého se nepíše (rozhovor), klávesnici nesleduje', async () => {
  function ReadOnlyList() {
    useStartAtNewest(() => undefined);

    return null;
  }
  await renderNative(<ReadOnlyList />);

  expect(nativeSystem.keyboardListeners).toEqual([]);
});

it('pole, Odeslat a Vrátit mají popisky pro čtečku', async () => {
  serve({ list: listOf(queued('Zítra se ozvu.')) });
  const screen = await open();

  expect(field(screen)?.props.accessibilityLabel).toBe('Napiš zprávu…');
  expect(send(screen)?.props.accessibilityRole).toBe('button');
  expect(undoButton(screen)?.props.accessibilityRole).toBe('button');
});
