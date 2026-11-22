import { act } from 'react';
import { expect, it, vi } from 'vitest';
import { nativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, tap, textsOf } from '@/testSupport/renderNative';
import { heardMessages, later, message, openRoom as open, radio, room, settle, setUpRoomScreen } from '@/testSupport/roomScreen';
import { field, keyOf, listOf, queued, type Reply, sendButton, serveWriting as serve, type, typed, undoButton, undoneOf, undoPath, undos, writeAndSend, writes } from '@/testSupport/roomWriting';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

setUpRoomScreen();

const waiting = () => queued('Zítra se ozvu.');

it('Vrátit je u čekající zprávy jen do undo_until ze serveru a po něm zmizí', async () => {
  vi.useFakeTimers({ toFake: ['Date', 'setInterval', 'clearInterval'] });
  vi.setSystemTime(new Date(2026, 10, 4, 16, 0));
  const shown = waiting();
  serve({ list: () => ({ status: 200, body: { messages: [shown] } }) });
  const screen = await open();

  expect(undoButton(screen)).toBeDefined();
  await act(async () => vi.advanceTimersByTime(59_000));
  expect(undoButton(screen)).toBeDefined();
  await act(async () => vi.advanceTimersByTime(2_000));
  expect(undoButton(screen)).toBeUndefined();
  expect(heardMessages(screen).at(-1)).toContain('Čeká na odeslání');
});

it('zpráva bez undo_until (výloha, odeslaná) Vrátit nemá', async () => {
  serve({ list: () => ({ status: 200, body: { messages: [message('tradesman', 'storefront', 'Dobrý den.', [4, 15, 0])] } }) });
  const screen = await open();

  expect(undoButton(screen)).toBeUndefined();
});

it('po Vrátit zpráva z historie zmizí a text se vrátí do pole; dvojí klepnutí vrátí jednou', async () => {
  const shown = waiting();
  const reply = later<Reply>();
  const server = serve({ list: () => ({ status: 200, body: { messages: [shown] } }), undo: () => reply.promise });
  const screen = await open();
  const button = undoButton(screen);

  await act(async () => {
    button?.props.onPress();
    button?.props.onPress();
  });
  await settle();
  expect(undos(server).map((request) => request.path)).toEqual([undoPath(shown.id)]);
  expect(undoButton(screen)?.props.accessibilityState).toEqual({ disabled: true, busy: true });

  reply.release({ status: 200, body: { ...shown, status: 'undone', undo_until: null } });
  await settle();

  expect(heardMessages(screen)).toEqual([]);
  expect(typed(screen)).toBe('Zítra se ozvu.');
});

it('po Vrátit nového pokusu po neznámém doručení zpráva zůstane jako neznámá, text se do pole nevrátí a hláška netvrdí, že nic neodešlo', async () => {
  const shown = waiting();
  serve({ list: listOf(shown), undo: () => ({ status: 200, body: { ...shown, status: 'unknown', undo_until: null } }) });
  const screen = await open();

  await type(screen, 'A ještě něco.');
  await tap(undoButton(screen));
  await settle();

  expect(heardMessages(screen)).toHaveLength(1);
  expect(heardMessages(screen).at(-1)).toContain('Zítra se ozvu.');
  expect(heardMessages(screen).at(-1)).toContain('Nevím, jestli došla');
  expect(undoButton(screen)).toBeUndefined();
  expect(typed(screen)).toBe('A ještě něco.');
  expect(textsOf(screen)).toContain('Vráceno, nový pokus neodejde. Nevím ale, jestli ta první došla.');
  expect(nativeSystem.announcements).toContain('Vráceno, nový pokus neodejde. Nevím ale, jestli ta první došla.');
  expect(nativeSystem.announcements.join(' ')).not.toContain('nic neodešlo');
});

it('rozepsaný text se vrácením nepřepíše', async () => {
  const shown = waiting();
  serve({ list: () => ({ status: 200, body: { messages: [shown] } }), undo: () => ({ status: 200, body: { ...shown, status: 'undone', undo_until: null } }) });
  const screen = await open();

  await type(screen, 'A ještě něco.');
  await tap(undoButton(screen));
  await settle();

  expect(typed(screen)).toBe('Zítra se ozvu.\nA ještě něco.');
});

it('když server vrácení odmítne, protože je pozdě, uživatel to vidí a zpráva zůstane bez Vrátit', async () => {
  const shown = waiting();
  let dispatched = false;
  serve({
    list: () => ({ status: 200, body: { messages: [dispatched ? { ...shown, status: 'dispatching', undo_until: null } : shown] } }),
    undo: () => {
      dispatched = true;

      return { status: 422, body: { code: 'already_dispatched', message: 'Zpráva už odešla nebo se odesílá, vrátit ji nejde.' } };
    },
  });
  const screen = await open();

  await tap(undoButton(screen));
  await settle();

  expect(textsOf(screen)).toContain('Zpráva už odešla nebo se odesílá, vrátit ji nejde.');
  expect(nativeSystem.announcements).toContain('Zpráva už odešla nebo se odesílá, vrátit ji nejde.');
  expect(heardMessages(screen)).toHaveLength(1);
  expect(undoButton(screen)).toBeUndefined();
  expect(typed(screen)).toBe('');
});

it('výpadek při vrácení zprávu nechá, Vrátit zůstane a opakování nese stejný klíč', async () => {
  const shown = waiting();
  const replies: Reply[] = ['network', { status: 200, body: { ...shown, status: 'undone', undo_until: null } }];
  const server = serve({ list: () => ({ status: 200, body: { messages: [shown] } }), undo: () => replies.shift() ?? 'network' });
  const screen = await open();

  await tap(undoButton(screen));
  await settle();

  expect(textsOf(screen)).toContain('Nepodařilo se spojit se serverem. Zkus to znovu.');
  expect(heardMessages(screen)).toHaveLength(1);

  await tap(undoButton(screen));
  await settle();

  const [first, second] = undos(server);
  expect(keyOf(second)).toBe(keyOf(first));
  expect(heardMessages(screen)).toEqual([]);
});

const fakeClock = () => {
  vi.useFakeTimers({ toFake: ['Date', 'setInterval', 'clearInterval'] });
  vi.setSystemTime(new Date(2026, 10, 4, 16, 0));
};

it('během běžícího odeslání je Vrátit vypnuté a nic neodejde; během vrácení je vypnuté Odeslat', async () => {
  const shown = waiting();
  const sending = later<Reply>();
  const undoing = later<Reply>();
  const server = serve({ list: listOf(shown), write: () => sending.promise, undo: () => undoing.promise });
  const screen = await open();

  await type(screen, 'Budu tam v 8.');
  await tap(sendButton(screen));
  await settle();
  expect(undoButton(screen)?.props.disabled).toBe(true);
  await tap(undoButton(screen));
  await act(async () => undoButton(screen)?.props.onPress());
  await settle();
  expect(undos(server)).toHaveLength(0);

  sending.release({ status: 201, body: queued('Budu tam v 8.') });
  await settle();
  await type(screen, 'Další.');
  await tap(undoButton(screen));
  await settle();
  expect(sendButton(screen)?.props.disabled).toBe(true);
  await act(async () => sendButton(screen)?.props.onPress());
  await settle();
  expect(writes(server)).toHaveLength(1);

  undoing.release(undoneOf(shown));
  await settle();
});

it('po úspěšném vrácení je další odeslání nová akce s novým klíčem', async () => {
  const onServer = queued('Budu tam v 8.');
  const server = serve({ write: () => ({ status: 201, body: onServer }), undo: () => undoneOf(onServer), list: listOf() });
  const screen = await open();

  await writeAndSend(screen, 'Budu tam v 8.');
  await tap(undoButton(screen));
  await settle();
  expect(typed(screen)).toBe('Budu tam v 8.');
  await tap(sendButton(screen));
  await settle();

  const [first, second] = writes(server);
  expect(second).toBeDefined();
  expect(keyOf(second)).not.toBe(keyOf(first));
});

it('vrácení zprávy z nejistého odeslání dá stejnému textu nový klíč a nezdvojí ho v poli', async () => {
  const onServer = queued('Budu tam v 8.');
  let accepted = false;
  const replies: Reply[] = ['network', { status: 201, body: queued('Budu tam v 8.') }];
  const server = serve({
    write: () => {
      accepted = true;

      return replies.shift() ?? 'network';
    },
    undo: () => undoneOf(onServer),
    list: () => ({ status: 200, body: { messages: accepted ? [onServer] : [] } }),
  });
  const screen = await open();

  await writeAndSend(screen, 'Budu tam v 8.');
  await tap(undoButton(screen));
  await settle();
  expect(typed(screen)).toBe('Budu tam v 8.');
  await tap(sendButton(screen));
  await settle();

  const [first, second] = writes(server);
  expect(keyOf(second)).not.toBe(keyOf(first));
});

it('po nejisté chybě Vrátit zůstane i po uplynutí okna a opakování nese stejný klíč a vrátí text', async () => {
  fakeClock();
  const shown = waiting();
  const replies: Reply[] = ['network', undoneOf(shown)];
  const server = serve({ list: listOf(shown), undo: () => replies.shift() ?? 'network' });
  const screen = await open();

  await tap(undoButton(screen));
  await settle();
  await act(async () => vi.advanceTimersByTime(61_000));
  expect(undoButton(screen)).toBeDefined();

  await tap(undoButton(screen));
  await settle();

  const [first, second] = undos(server);
  expect(keyOf(second)).toBe(keyOf(first));
  expect(typed(screen)).toBe('Zítra se ozvu.');
});

it('undo_until s mikrosekundami ze serveru platí a po něm Vrátit zmizí', async () => {
  fakeClock();
  const shown = { ...waiting(), undo_until: new Date(Date.now() + 60_000).toISOString().replace('Z', '456Z') };
  expect(shown.undo_until).toMatch(/\.\d{6}Z$/);
  serve({ list: listOf(shown) });
  const screen = await open();

  expect(undoButton(screen)).toBeDefined();
  await act(async () => vi.advanceTimersByTime(61_000));
  expect(undoButton(screen)).toBeUndefined();
});

it('nečitelný undo_until Vrátit neukáže', async () => {
  serve({ list: listOf({ ...waiting(), undo_until: 'není čas' }) });
  const screen = await open();

  expect(undoButton(screen)).toBeUndefined();
});

it('po vrácení se vrátí i kanál zprávy, ať oprava neodejde jinudy', async () => {
  const shown = queued('Zítra se ozvu.', 'email');
  const server = serve({ list: listOf(shown), undo: () => undoneOf(shown), shownRoom: { ...room, channels: ['sms', 'email'], reply_channel: 'sms' } });
  const screen = await open();

  await tap(undoButton(screen));
  await settle();
  await tap(sendButton(screen));
  await settle();

  expect(writes(server).map((request) => request.body)).toEqual([{ text: 'Zítra se ozvu.', channel: 'email' }]);
});

it('když není kudy psát, vrácený text je pořád vidět', async () => {
  const shown = waiting();
  serve({ list: listOf(shown), undo: () => undoneOf(shown), shownRoom: { ...room, channels: [], reply_channel: null } });
  const screen = await open();

  await tap(undoButton(screen));
  await settle();

  expect(field(screen)).toBeUndefined();
  expect(textsOf(screen)).toContain('Zítra se ozvu.');
});

it('zpětná pilulka během vracení nikam nevede', async () => {
  const shown = waiting();
  const reply = later<Reply>();
  serve({ list: listOf(shown), undo: () => reply.promise });
  const screen = await open();

  await tap(undoButton(screen));
  await settle();
  await tap(buttonNamed(screen, 'Zpět k Báře'));

  expect(nativeSystem.navigations).toEqual([]);
  reply.release(undoneOf(shown));
  await settle();
});

it('vrácení jiné zprávy po nejistém odeslání klíč nechá', async () => {
  const other = queued('Jiná zpráva.');
  const replies: Reply[] = ['network', { status: 201, body: queued('Budu tam v 8.') }];
  const server = serve({ write: () => replies.shift() ?? 'network', list: listOf(other), undo: () => undoneOf(other) });
  const screen = await open();

  await writeAndSend(screen, 'Budu tam v 8.');
  await tap(undoButton(screen));
  await settle();
  await type(screen, 'Budu tam v 8.');
  await tap(sendButton(screen));
  await settle();

  const [first, second] = writes(server);
  expect(second).toBeDefined();
  expect(keyOf(second)).toBe(keyOf(first));
});

it('vrácení zprávy se stejným textem jiným kanálem po nejistém odeslání klíč nechá', async () => {
  const other = queued('Budu tam v 8.', 'email');
  const replies: Reply[] = ['network', { status: 201, body: queued('Budu tam v 8.') }];
  const server = serve({ write: () => replies.shift() ?? 'network', list: listOf(other), undo: () => undoneOf(other), shownRoom: { ...room, channels: ['sms', 'email'], reply_channel: 'sms' } });
  const screen = await open();

  await writeAndSend(screen, 'Budu tam v 8.');
  await tap(undoButton(screen));
  await settle();
  await tap(buttonNamed(screen, 'Kanál: e-mail'));
  await tap(radio(screen, 'SMS'));
  await tap(sendButton(screen));
  await settle();

  const [first, second] = writes(server);
  expect(second?.body).toEqual({ text: 'Budu tam v 8.', channel: 'sms' });
  expect(keyOf(second)).toBe(keyOf(first));
});

it('když vrácení dopadlo nejistě a neběží, jde odeslat i odejít', async () => {
  const shown = waiting();
  const server = serve({ list: listOf(shown), undo: () => 'network' });
  const screen = await open();

  await tap(undoButton(screen));
  await settle();
  await writeAndSend(screen, 'Budu tam v 8.');

  expect(writes(server)).toHaveLength(1);
  await tap(buttonNamed(screen, 'Zpět k Báře'));
  expect(nativeSystem.navigations).toEqual([{ method: 'back' }]);
});

it('odmítnuté vrácení se zachovaným undo_until drží Vrátit jen do konce okna', async () => {
  fakeClock();
  const shown = waiting();
  serve({ list: listOf(shown), undo: () => ({ status: 422, body: { code: 'not_allowed', message: 'Tohle vrátit nejde.' } }) });
  const screen = await open();

  await tap(undoButton(screen));
  await settle();
  expect(textsOf(screen)).toContain('Tohle vrátit nejde.');
  expect(undoButton(screen)).toBeDefined();

  await act(async () => vi.advanceTimersByTime(61_000));
  expect(undoButton(screen)).toBeUndefined();
});

it('běžící vrácení přes undo_until tlačítko nechá a pořád ukazuje, že pracuje', async () => {
  fakeClock();
  const shown = waiting();
  const reply = later<Reply>();
  serve({ list: listOf(shown), undo: () => reply.promise });
  const screen = await open();

  await tap(undoButton(screen));
  await settle();
  await act(async () => vi.advanceTimersByTime(61_000));

  expect(undoButton(screen)?.props.accessibilityState).toEqual({ disabled: true, busy: true });
  reply.release(undoneOf(shown));
  await settle();
  expect(typed(screen)).toBe('Zítra se ozvu.');
});
