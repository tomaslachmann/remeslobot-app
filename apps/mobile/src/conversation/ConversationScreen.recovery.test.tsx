import { act } from 'react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { DAY_PATH, ENTRIES_PATH, entry, open, page, requests, said, SEEN_PATH, settle, typeAndSend } from '../testSupport/conversationScreen';
import { nativeSystem, resetNativeSystem, setAppState } from '../testSupport/nativeMock';
import { byType, textsOf, unmountAll } from '../testSupport/renderNative';
import type { ConversationEntry } from './conversationSource';
import { SEEN_AFTER_MS } from './seen/useReportSeen';

vi.mock('react-native', async () => (await import('../testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('../testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('../testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('../testSupport/nativeMock')).routerMock);
vi.mock('../ui/icon/Icon', async () => (await import('../testSupport/nativeMock')).iconMock);
vi.mock('../services/ServicesContext', async () => (await import('../testSupport/servicesMock')).servicesContextMock);

beforeEach(() => resetNativeSystem());
afterEach(async () => {
  vi.useRealTimers();
  await unmountAll();
});

const elapse = async (ms: number, steps = 10) => {
  for (let step = 0; step < steps; step++) await act(async () => vi.advanceTimersByTimeAsync(ms / steps));
};
const fakeTimers = () => vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] });
const ball = (screen: Parameters<typeof textsOf>[0]) => textsOf(screen).filter((text) => text === 'mluví' || text === 'mlčí');

it('nepovedené znovunačtení prázdného dne se po výpadku zopakuje', async () => {
  let online = true;
  let entries: ConversationEntry[] = [];
  const { screen, socket } = await open(() => (online ? { status: 200, body: page(entries, { changes: null }) } : 'network'));
  online = false;
  entries = [entry(40, 'assistant', 'Dobré ráno.')];
  fakeTimers();
  await act(async () => socket.emit({ type: 'entry_added', seq: 40 }));
  await elapse(100);
  online = true;
  await elapse(120_000, 40);

  expect(said(screen)).toContain('Dobré ráno.');
});

it('odpověď po první zprávě dne přes nepovedené znovunačtení dorazí', async () => {
  let online = true;
  const own = entry(1, 'tradesman', 'První');
  let entries: ConversationEntry[] = [];
  const { screen, socket } = await open((request) => {
    if (request.method === 'PUT') return { status: 200, body: own };

    return online ? { status: 200, body: page(entries, { changes: null }) } : 'network';
  });
  await typeAndSend(screen, 'První');
  online = false;
  entries = [own, entry(2, 'assistant', 'Odpověď.')];
  fakeTimers();
  await act(async () => socket.emit({ type: 'entry_added', seq: 2 }));
  await elapse(100);
  online = true;
  await elapse(120_000, 40);

  expect(said(screen)).toContain('Odpověď.');
});

it('událost během znovunačtení prázdného dne se neztratí', async () => {
  let entries: ConversationEntry[] = [];
  let release: (() => void) | null = null;
  let hold = false;
  const { screen, socket } = await open(() => {
    const snapshot = { status: 200, body: page(entries, { changes: null }) };

    return hold ? new Promise((resolve) => (release = () => resolve(snapshot))) : snapshot;
  });
  hold = true;
  await act(async () => socket.opened());
  await settle();
  hold = false;
  entries = [entry(40, 'assistant', 'Dobré ráno.')];
  await act(async () => socket.emit({ type: 'entry_added', seq: 40 }));
  await act(async () => release?.());
  await settle();
  await settle();

  expect(said(screen)).toContain('Dobré ráno.');
});

it('vlastní zpráva během načtení prázdného dne nezmizí', async () => {
  let release: (() => void) | null = null;
  let hold = false;
  const own = entry(1, 'tradesman', 'První');
  let entries: ConversationEntry[] = [];
  const { screen, client } = await open((request) => {
    if (request.method === 'PUT') return { status: 200, body: own };
    const snapshot = { status: 200, body: page(entries, { changes: null }) };

    return hold ? new Promise((resolve) => (release = () => resolve(snapshot))) : snapshot;
  });
  hold = true;
  await act(async () => void client.refetchQueries());
  await settle();
  hold = false;
  entries = [own];
  await typeAndSend(screen, 'První');
  await act(async () => release?.());
  await settle();
  await settle();

  expect(textsOf(screen)).toContain('První');
});

it('nepovedené načtení víc dnů neposune kurzor přes nedočtenou odpověď', async () => {
  const unread = entry(11, 'assistant', 'Nedočtená.', 'turn-1');
  const own = entry(12, 'tradesman', 'Dotaz');
  let failOlder = false;
  const { screen, server, socket, client } = await open((request) => {
    if (request.method === 'PUT') return { status: 200, body: own };
    if (request.path === ENTRIES_PATH) {
      return { status: 200, body: { entries: [unread, own].filter((row) => row.seq > Number(request.query.after_seq)) } };
    }
    if (request.query.date) return failOlder ? 'network' : { status: 200, body: page([entry(1, 'tradesman', 'Včera')], { date: '2026-11-05', changes: null }) };
    const today = failOlder ? [entry(10, 'tradesman', 'Haló'), unread, own] : [entry(10, 'tradesman', 'Haló')];

    return { status: 200, body: page(today, { changes: null, previous_day: { date: '2026-11-05', line: 'Včera' } as never }) };
  });
  await act(async () => {
    screen
      .queryAll((node) => node.props.accessibilityRole === 'button' && typeof node.props.onPress === 'function')
      .find((node) => textsOf(node).includes('Včera'))
      ?.props.onPress();
  });
  await settle();
  await typeAndSend(screen, 'Dotaz');
  failOlder = true;
  await act(async () => void client.refetchQueries());
  await settle();
  await act(async () => socket.emit({ type: 'entry_added', seq: 11 }));
  await settle();

  expect(requests(server, 'GET', ENTRIES_PATH).map((request) => request.query.after_seq)).toEqual(['10']);
  expect(said(screen)).toContain('Nedočtená.');
});

it('po odmontování se nepovedené dočtení neopakuje', async () => {
  let release: (() => void) | null = null;
  let held = false;
  const { server, socket } = await open((request) => {
    if (request.path !== ENTRIES_PATH) return { status: 200, body: page([entry(1, 'tradesman', 'Haló')]) };
    if (held) return 'network';
    held = true;

    return new Promise((resolve) => (release = () => resolve('network')));
  });
  await act(async () => socket.emit({ type: 'entry_added', seq: 2 }));
  await settle();
  await unmountAll();
  fakeTimers();
  (release as (() => void) | null)?.();
  await vi.advanceTimersByTimeAsync(0);
  const atUnmount = requests(server, 'GET', ENTRIES_PATH).length;
  await vi.advanceTimersByTimeAsync(360_000);

  expect(requests(server, 'GET', ENTRIES_PATH)).toHaveLength(atUnmount);
});

it('odmítnutí serveru se dokola neopakuje, další událost zkusí znovu', async () => {
  const { server, socket } = await open((request) =>
    request.path === ENTRIES_PATH
      ? { status: 403, body: { code: 'forbidden', message: 'Nemáš přístup.' } }
      : { status: 200, body: page([entry(1, 'tradesman', 'Haló')]) },
  );
  fakeTimers();
  await act(async () => socket.emit({ type: 'entry_added', seq: 2 }));
  await elapse(120_000, 20);
  expect(requests(server, 'GET', ENTRIES_PATH)).toHaveLength(1);

  await act(async () => socket.emit({ type: 'entry_added', seq: 3 }));
  await elapse(100);
  expect(requests(server, 'GET', ENTRIES_PATH)).toHaveLength(2);
});

it('když spojení spadne uprostřed odpovědi, Bára dořekne a koule zmlkne', async () => {
  const { screen, socket } = await open(() => ({ status: 200, body: page([entry(1, 'tradesman', 'Haló')]) }));
  fakeTimers();
  await act(async () => socket.emit({ type: 'turn_event', turn_id: 'turn-1', event: { type: 'text_delta', text: 'Zítra máš volno' } }));
  await elapse(5_000);
  expect(ball(screen)).toEqual(['mluví']);

  await act(async () => socket.dropped());
  await elapse(10_000);

  expect(said(screen)).toContain('Zítra máš volno');
  expect(ball(screen)).toEqual(['mlčí']);
});

it('rozepsaná odpověď bez konce po chvíli ticha koulí nemluví', async () => {
  const { screen, socket } = await open(() => ({ status: 200, body: page([entry(1, 'tradesman', 'Haló')]) }));
  fakeTimers();
  await act(async () => socket.emit({ type: 'turn_event', turn_id: 'turn-1', event: { type: 'text_delta', text: 'Zítra máš volno, ale' } }));
  await elapse(20_000);
  expect(ball(screen)).toEqual(['mluví']);

  await elapse(40_000);
  expect(ball(screen)).toEqual(['mlčí']);
});

it('předchozí věta, která doběhla bez čekání, koule po zahození rozepsané odpovědi nezasekne', async () => {
  const { screen, socket } = await open((request) =>
    request.path === ENTRIES_PATH
      ? { status: 200, body: { entries: [entry(2, 'assistant', 'První věta.', 'turn-1')] } }
      : { status: 200, body: page([entry(1, 'tradesman', 'Haló')]) },
  );
  fakeTimers();
  await act(async () => socket.emit({ type: 'entry_added', seq: 2 }));
  await elapse(100, 2);
  await act(async () => socket.emit({ type: 'turn_event', turn_id: 'turn-2', event: { type: 'text_delta', text: 'Další ' } }));
  await elapse(10_000);
  expect(ball(screen)).toEqual(['mluví']);

  await act(async () => socket.emit({ type: 'turn_event', turn_id: 'turn-2', event: { type: 'error', category: 'provider', message: 'x' } }));
  await elapse(10_000);

  expect(ball(screen)).toEqual(['mlčí']);
});

/** Odeslání, která selžou, až je test pustí: první `release()` pustí první zprávu. */
async function failingSends() {
  const waiting: (() => void)[] = [];
  const { screen } = await open((request) =>
    request.method === 'PUT' ? new Promise((resolve) => waiting.push(() => resolve('network'))) : { status: 200, body: page([]) },
  );
  const input = () => byType(screen, 'TextInput')[0];
  const send = async (text: string) => {
    await act(async () => input()?.props.onChangeText(text));
    await act(async () => {
      screen.queryAll((node) => node.props.accessibilityLabel === 'Odeslat')[0]?.props.onPress?.();
    });
    await settle();
  };
  const release = async () => {
    await act(async () => waiting.shift()?.());
    await settle();
  };

  return { input, send, release };
}

it('dvě neodeslané zprávy se vrátí v pořadí, v jakém byly napsané', async () => {
  const { input, send, release } = await failingSends();
  await send('A');
  await send('B');
  await release();
  await release();

  expect(input()?.props.value).toBe('A B');
});

it('čtečka přečte větu jednou, ani po zahození rozepsané odpovědi ne podruhé', async () => {
  const { socket } = await open((request) =>
    request.path === ENTRIES_PATH
      ? { status: 200, body: { entries: [entry(2, 'assistant', 'První věta.', 'turn-1')] } }
      : { status: 200, body: page([entry(1, 'tradesman', 'Haló')], { changes: null }) },
  );
  await act(async () => socket.emit({ type: 'entry_added', seq: 2 }));
  await settle();
  await act(async () => socket.emit({ type: 'turn_event', turn_id: 'turn-2', event: { type: 'text_delta', text: 'Další ' } }));
  await settle();
  await act(async () => socket.opened());
  await settle();

  expect(nativeSystem.announcements).toEqual(['První věta.']);
});

it('po návratu z pozadí se viděný záznam nahlásí i bez posunu seznamu', async () => {
  const { screen, server } = await open((request) => (request.path === SEEN_PATH ? { status: 200, body: {} } : { status: 200, body: page([entry(5, 'assistant', 'Věta.')]) }));
  const list = byType(screen, 'FlatList')[0];
  fakeTimers();
  await act(async () => list?.props.onViewableItemsChanged({ viewableItems: [{ item: { seq: 5 } }] }));
  await act(async () => setAppState('background'));
  await elapse(SEEN_AFTER_MS * 2);
  expect(requests(server, 'PUT', SEEN_PATH).concat(requests(server, 'POST', SEEN_PATH))).toHaveLength(0);

  await act(async () => setAppState('active'));
  await elapse(SEEN_AFTER_MS);

  expect(requests(server, 'PUT', SEEN_PATH).concat(requests(server, 'POST', SEEN_PATH))).toHaveLength(1);
});

const MAINTENANCE = { status: 503, body: { message: 'Probíhá údržba. Zkus to za pár minut znovu.' } };

it('po skončení údržby se odpověď dočte sama', async () => {
  let down = false;
  const { screen, socket } = await open((request) => {
    if (request.path === ENTRIES_PATH) return down ? MAINTENANCE : { status: 200, body: { entries: [entry(2, 'assistant', 'Odpověď.', 'turn-1')] } };

    return { status: 200, body: page([entry(1, 'tradesman', 'Haló')]) };
  });
  down = true;
  fakeTimers();
  await act(async () => socket.emit({ type: 'entry_added', seq: 2 }));
  await elapse(100);
  down = false;
  await elapse(120_000, 40);

  expect(said(screen)).toContain('Odpověď.');
});

it('po skončení údržby se načte i prázdný den a hláška zmizí', async () => {
  let down = false;
  let entries: ConversationEntry[] = [];
  const { screen, socket } = await open(() => (down ? MAINTENANCE : { status: 200, body: page(entries, { changes: null }) }));
  down = true;
  entries = [entry(2, 'assistant', 'Odpověď.', 'turn-1')];
  fakeTimers();
  await act(async () => socket.emit({ type: 'entry_added', seq: 2 }));
  await elapse(100);
  down = false;
  await elapse(120_000, 40);

  expect(said(screen)).toContain('Odpověď.');
  expect(textsOf(screen)).not.toContain(MAINTENANCE.body.message);
});

it('opakovaný pokus tahu po tichu text nahradí, věty se neslepí', async () => {
  const { screen, socket } = await open(() => ({ status: 200, body: page([entry(1, 'tradesman', 'Haló')]) }));
  fakeTimers();
  await act(async () => socket.emit({ type: 'turn_event', turn_id: 'turn-1', event: { type: 'text_delta', text: 'Zítra máš vol' } }));
  await elapse(190_000);
  await act(async () => socket.emit({ type: 'turn_event', turn_id: 'turn-1', event: { type: 'text_delta', text: 'Zítra máš volno. ' } }));
  await elapse(100, 2);

  expect(said(screen).join(' ')).toContain('Zítra máš volno.');
  expect(said(screen).join(' ')).not.toContain('volZítra');
});

it('dvě stejné odpovědi po sobě čtečka přečte obě, každou jednou', async () => {
  let entries: ConversationEntry[] = [entry(1, 'tradesman', 'Haló')];
  const { socket } = await open((request) =>
    request.path === ENTRIES_PATH
      ? { status: 200, body: { entries: entries.filter((row) => row.seq > Number(request.query.after_seq)) } }
      : { status: 200, body: page([entry(1, 'tradesman', 'Haló')], { changes: null }) },
  );
  const answer = async (turn: string, seq: number) => {
    await act(async () => socket.emit({ type: 'turn_event', turn_id: turn, event: { type: 'text_delta', text: 'Hotovo.' } }));
    await act(async () => socket.emit({ type: 'turn_event', turn_id: turn, event: { type: 'done' } as never }));
    entries = [...entries, entry(seq, 'assistant', 'Hotovo.', turn)];
    await act(async () => socket.emit({ type: 'entry_added', seq }));
    await settle();
  };
  await answer('turn-1', 2);
  await answer('turn-2', 3);

  expect(nativeSystem.announcements).toEqual(['Hotovo.', 'Hotovo.']);
});

it('čtečka čte jen uložené věty: useknutý text ani návrat k předchozí větě ne', async () => {
  let entries = [entry(2, 'assistant', 'První.', 'turn-1')];
  const { socket } = await open((request) =>
    request.path === ENTRIES_PATH
      ? { status: 200, body: { entries: entries.filter((row) => row.seq > Number(request.query.after_seq)) } }
      : { status: 200, body: page([entry(1, 'tradesman', 'Haló')], { changes: null }) },
  );
  await act(async () => socket.emit({ type: 'entry_added', seq: 2 }));
  await settle();
  await act(async () => socket.emit({ type: 'turn_event', turn_id: 'turn-2', event: { type: 'text_delta', text: 'Dru' } }));
  await act(async () => socket.emit({ type: 'turn_event', turn_id: 'turn-2', event: { type: 'done' } as never }));
  await settle();
  await act(async () => socket.opened());
  await settle();
  entries = [entry(2, 'assistant', 'První.', 'turn-1'), entry(3, 'assistant', 'Druhá.', 'turn-2')];
  await act(async () => socket.emit({ type: 'entry_added', seq: 3 }));
  await settle();

  expect(nativeSystem.announcements).toEqual(['První.', 'Druhá.']);
});

it('čtečka nečte větu useknutou pádem spojení', async () => {
  const { socket } = await open(() => ({ status: 200, body: page([entry(1, 'tradesman', 'Haló')], { changes: null }) }));
  await act(async () => socket.emit({ type: 'turn_event', turn_id: 'turn-1', event: { type: 'text_delta', text: 'Zítra máš vol' } }));
  await settle();
  await act(async () => socket.dropped());
  await settle();

  expect(nativeSystem.announcements).toEqual([]);
});

it('nepovedené první načtení se samo neopakuje, čtečka chybu přečte jednou a zůstane tlačítko', async () => {
  const { screen, socket, server } = await open(() => ({ status: 500, body: {} }));
  fakeTimers();
  const before = requests(server, 'GET', DAY_PATH).length;
  await act(async () => socket.opened());
  await elapse(120_000, 60);

  expect(requests(server, 'GET', DAY_PATH)).toHaveLength(before);
  expect(nativeSystem.announcements.length).toBeLessThanOrEqual(1);
  expect(textsOf(screen)).toContain('Zkusit znovu');
});

it('klepnutí na Minule během načítání prázdného dne neztratí novou odpověď', async () => {
  let hold = false;
  let release: (() => void) | null = null;
  let entries: ConversationEntry[] = [];
  const { screen, socket } = await open((request) => {
    if (request.query.date) return { status: 200, body: page([entry(1, 'tradesman', 'Včera')], { date: '2026-11-05', changes: null }) };
    const snapshot = { status: 200, body: page(entries, { changes: null, previous_day: { date: '2026-11-05', line: 'Včera' } as never }) };

    return hold ? new Promise((resolve) => (release = () => resolve(snapshot))) : snapshot;
  });
  hold = true;
  entries = [entry(2, 'assistant', 'Odpověď.', 'turn-1')];
  await act(async () => socket.emit({ type: 'entry_added', seq: 2 }));
  await settle();
  await act(async () => {
    screen
      .queryAll((node) => node.props.accessibilityRole === 'button' && typeof node.props.onPress === 'function')
      .find((node) => textsOf(node).includes('Včera'))
      ?.props.onPress();
  });
  await settle();
  hold = false;
  await act(async () => release?.());
  await settle();
  await settle();

  expect(said(screen)).toContain('Odpověď.');
});

it('text upravený řemeslníkem další neúspěch nerozsekne', async () => {
  const { input, send, release } = await failingSends();
  await send('Ahoj');
  await send('B');
  await release();
  expect(input()?.props.value).toBe('Ahoj');

  await act(async () => input()?.props.onChangeText('Ahojky'));
  await release();

  expect(input()?.props.value).toBe('B Ahojky');
});

it('po nepovedeném prvním načtení událost ze serveru obrazovku jednou obnoví', async () => {
  let down = true;
  const { screen, socket, server } = await open(() => (down ? { status: 500, body: {} } : { status: 200, body: page([entry(2, 'assistant', 'Odpověď.', 'turn-1')]) }));
  expect(textsOf(screen)).toContain('Zkusit znovu');
  const before = requests(server, 'GET', DAY_PATH).length;
  down = false;
  await act(async () => socket.emit({ type: 'entry_added', seq: 2 }));
  await settle();

  expect(requests(server, 'GET', DAY_PATH)).toHaveLength(before + 1);
  expect(textsOf(screen)).not.toContain('Zkusit znovu');
});

it('po nepovedeném prvním načtení úspěšné odeslání obrazovku obnoví', async () => {
  let down = true;
  const own = entry(3, 'tradesman', 'Dotaz');
  const { screen } = await open((request) => {
    if (request.method === 'PUT') return { status: 200, body: own };

    return down ? { status: 500, body: {} } : { status: 200, body: page([own], { changes: null }) };
  });
  down = false;
  await typeAndSend(screen, 'Dotaz');

  expect(textsOf(screen)).toContain('Dotaz');
  expect(textsOf(screen)).not.toContain('Zkusit znovu');
});

it('klepnutí na Minule během načítání se neztratí, starší den se načte hned po něm', async () => {
  let hold = false;
  let release: (() => void) | null = null;
  const { screen, server, client } = await open((request) => {
    if (request.query.date) return { status: 200, body: page([entry(1, 'tradesman', 'Včera')], { date: '2026-11-05', changes: null }) };
    const snapshot = { status: 200, body: page([], { changes: null, previous_day: { date: '2026-11-05', line: 'Včera' } as never }) };

    return hold ? new Promise((resolve) => (release = () => resolve(snapshot))) : snapshot;
  });
  hold = true;
  await act(async () => void client.refetchQueries());
  await settle();
  await act(async () => {
    screen
      .queryAll((node) => node.props.accessibilityRole === 'button' && typeof node.props.onPress === 'function')
      .find((node) => textsOf(node).includes('Včera'))
      ?.props.onPress();
  });
  await settle();
  hold = false;
  await act(async () => release?.());
  await settle();

  expect(requests(server, 'GET', DAY_PATH).filter((request) => request.query.date === '2026-11-05')).toHaveLength(1);
});
