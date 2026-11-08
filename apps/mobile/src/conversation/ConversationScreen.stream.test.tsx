import type { ConversationStreamMessage } from '@remeslobot/contracts';
import { act } from 'react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { DAY_PATH, ENTRIES_PATH, entry, MESSAGES_PATH, open, page, requests, said, settle, typeAndSend } from '@/testSupport/conversationScreen';
import { nativeSystem, resetNativeSystem, setAppState } from '@/testSupport/nativeMock';
import { byLabel, byType, tap, textsOf, unmountAll } from '@/testSupport/renderNative';
import type { ConversationEntry } from './conversationSource';
import { FIRST_RETRY_MS } from './stream/conversationSocket';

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

const byField = (screen: Parameters<typeof byType>[0]) => byType(screen, 'TextInput')[0];

it('druh zprávy, který aplikace nezná, přeskočí', async () => {
  const { screen, socket } = await open(() => ({ status: 200, body: page([entry(1, 'assistant', 'Haló')]) }));
  const unknown = { type: 'something_new' } as unknown as ConversationStreamMessage;
  const unknownEvent = { type: 'turn_event', turn_id: 't', event: { type: 'something_new' } } as unknown as ConversationStreamMessage;

  await act(async () => socket.emit(unknown));
  await act(async () => socket.emit(unknownEvent));
  await settle();

  expect(textsOf(screen)).toContain('Haló');
});

it('entry_added dočte nový záznam po kurzoru bez znovuotevření', async () => {
  const { screen, server, socket } = await open((request) =>
    request.path === ENTRIES_PATH
      ? { status: 200, body: { entries: [entry(2, 'assistant', 'Zítra máš volno.')] } }
      : { status: 200, body: page([entry(1, 'tradesman', 'Co mám zítra?')]) },
  );

  await act(async () => socket.emit({ type: 'entry_added', seq: 2 }));
  await settle();

  expect(requests(server, 'GET', ENTRIES_PATH)[0]?.query).toEqual({ after_seq: '1', limit: '100' });
  expect(said(screen)).toContain('Zítra máš volno.');
});

it('prázdný den nedočítá celou historii, ale načte den znovu', async () => {
  let entries: ConversationEntry[] = [];
  const { screen, server, socket } = await open(() => ({ status: 200, body: page(entries) }));

  entries = [entry(40, 'assistant', 'Dobré ráno.')];
  await act(async () => socket.emit({ type: 'entry_added', seq: 40 }));
  await settle();

  expect(requests(server, 'GET', ENTRIES_PATH)).toEqual([]);
  expect(said(screen)).toContain('Dobré ráno.');
});

it('text_delta se skládá do rozepsané odpovědi a hotový záznam ji nahradí', async () => {
  const { screen, socket } = await open((request) =>
    request.path === ENTRIES_PATH
      ? { status: 200, body: { entries: [entry(2, 'assistant', 'Zítra máš volno.', 'turn-1')] } }
      : { status: 200, body: page([entry(1, 'tradesman', 'Co mám zítra?')]) },
  );

  await act(async () => socket.emit({ type: 'turn_event', turn_id: 'turn-1', event: { type: 'text_delta', text: 'Zítra ' } }));
  await act(async () => socket.emit({ type: 'turn_event', turn_id: 'turn-1', event: { type: 'text_delta', text: 'máš' } }));
  await settle();
  expect(said(screen)).toContain('Zítra máš');

  await act(async () => socket.emit({ type: 'entry_added', seq: 2 }));
  await settle();
  expect(said(screen)).not.toContain('Zítra máš');
  expect(said(screen).filter((text) => text === 'Zítra máš volno.')).toHaveLength(1);
});

it('rozepsaná věta a její hotový záznam jsou tentýž řádek, věta se nespouští znovu', async () => {
  const { screen, socket } = await open((request) =>
    request.path === ENTRIES_PATH
      ? { status: 200, body: { entries: [entry(2, 'assistant', 'Zítra máš volno.', 'turn-1')] } }
      : { status: 200, body: page([entry(1, 'tradesman', 'Co mám zítra?')]) },
  );
  await act(async () => socket.emit({ type: 'turn_event', turn_id: 'turn-1', event: { type: 'text_delta', text: 'Zítra ' } }));
  const line = () => byType(screen, 'View').find((node) => node.props.accessibilityLabel?.startsWith('Bára: '));
  const before = line();
  expect(before).toBeDefined();
  await settle();

  await act(async () => socket.emit({ type: 'entry_added', seq: 2 }));
  await settle();

  expect(line()).toBe(before);
});

it('koule mluví, dokud Bára větu nedořekne, ne jen dokud chodí text', async () => {
  const { screen, socket } = await open((request) =>
    request.path === ENTRIES_PATH
      ? { status: 200, body: { entries: [entry(2, 'assistant', 'Dobrý den.', 'turn-1')] } }
      : { status: 200, body: page([entry(1, 'tradesman', 'Haló')]) },
  );
  expect(textsOf(screen)).toContain('mlčí');

  vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] });
  await act(async () => socket.emit({ type: 'turn_event', turn_id: 'turn-1', event: { type: 'text_delta', text: 'Dobrý ' } }));
  expect(textsOf(screen)).toContain('mluví');

  await act(async () => socket.emit({ type: 'entry_added', seq: 2 }));
  await act(async () => vi.advanceTimersByTimeAsync(100));
  expect(said(screen)).toContain('Dobrý den.');
  expect(textsOf(screen)).toContain('mluví');

  // Každé slovo naplánuje další až v efektu, ten proběhne na konci `act`.
  for (let word = 0; word < 6; word++) await act(async () => vi.advanceTimersByTimeAsync(1_000));
  vi.useRealTimers();
  expect(textsOf(screen)).toContain('mlčí');
});

it('vlastní odeslaná zpráva kouli nerozmluví', async () => {
  const { screen } = await open((request) =>
    request.method === 'PUT' ? { status: 200, body: entry(1, 'tradesman', 'Haló') } : { status: 200, body: page([], { changes: null }) },
  );

  await typeAndSend(screen, 'Haló');

  expect(textsOf(screen)).toContain('Haló');
  expect(textsOf(screen)).toContain('mlčí');
});

it('věta z otevření rozhovoru se po slovech nepřehrává, nová ano', async () => {
  const { screen, socket } = await open((request) =>
    request.path === ENTRIES_PATH
      ? { status: 200, body: { entries: [entry(2, 'assistant', 'Nová věta.')] } }
      : { status: 200, body: page([entry(1, 'assistant', 'Stará věta.')]) },
  );
  expect(textsOf(screen)).toContain('Stará věta.');

  await act(async () => socket.emit({ type: 'entry_added', seq: 2 }));
  await settle();

  expect(textsOf(screen)).toEqual(expect.arrayContaining(['Nová', 'věta.']));
});

it('chyba tahu rozepsaný text zahodí', async () => {
  const { screen, socket } = await open(() => ({ status: 200, body: page([]) }));

  await act(async () => socket.emit({ type: 'turn_event', turn_id: 'turn-1', event: { type: 'text_delta', text: 'Zítra' } }));
  await settle();
  expect(said(screen)).toContain('Zítra');

  await act(async () => socket.emit({ type: 'turn_event', turn_id: 'turn-1', event: { type: 'error', category: 'provider', message: 'x' } }));
  await settle();
  expect(said(screen)).not.toContain('Zítra');
});

it('po obnovení spojení dočte, co zmeškal', async () => {
  const { screen, socket } = await open((request) =>
    request.path === ENTRIES_PATH
      ? { status: 200, body: { entries: [entry(2, 'assistant', 'Zatímco jsi byl pryč.')] } }
      : { status: 200, body: page([entry(1, 'tradesman', 'Haló')]) },
  );

  await act(async () => socket.opened());
  await settle();

  expect(said(screen)).toContain('Zatímco jsi byl pryč.');
});

it('vlastní zpráva neposune kurzor přes nedočtenou odpověď Báry', async () => {
  const entries = [entry(11, 'assistant', 'Odpověď, která se ještě nedočetla.', 'turn-1'), entry(12, 'tradesman', 'Další dotaz')];
  const { screen, server, socket } = await open((request) => {
    if (request.method === 'PUT') return { status: 200, body: entries[1] };
    if (request.path === ENTRIES_PATH) return { status: 200, body: { entries: entries.filter((row) => row.seq > Number(request.query.after_seq)) } };

    return { status: 200, body: page([entry(10, 'tradesman', 'Haló')]) };
  });

  await typeAndSend(screen, 'Další dotaz');
  await act(async () => socket.emit({ type: 'entry_added', seq: 11 }));
  await settle();

  expect(requests(server, 'GET', ENTRIES_PATH).map((request) => request.query.after_seq)).toEqual(['10']);
  expect(said(screen)).toContain('Odpověď, která se ještě nedočetla.');
  expect(textsOf(screen)).toContain('Další dotaz');
});

it('první zpráva dne nezacyklí načítání', async () => {
  let saved = false;
  const own = entry(1, 'tradesman', 'První');
  const { screen, server } = await open((request) => {
    if (request.method !== 'PUT') return { status: 200, body: page(saved ? [own] : []) };
    saved = true;

    return { status: 200, body: own };
  });

  await typeAndSend(screen, 'První');
  await settle();

  expect(textsOf(screen)).toContain('První');
  expect(requests(server, 'GET', ENTRIES_PATH)).toEqual([]);
  expect(requests(server, 'GET', '/companies/firma-1/conversation/day').length).toBeLessThan(3);
});

it('co přibude během prvního načtení dne, se po něm dočte', async () => {
  let release: () => void = () => undefined;
  const { screen, socket } = await open((request) =>
    request.path === ENTRIES_PATH
      ? { status: 200, body: { entries: [entry(2, 'assistant', 'Přišlo během načítání.')] } }
      : new Promise((resolve) => (release = () => resolve({ status: 200, body: page([entry(1, 'tradesman', 'Haló')]) }))),
  );

  await act(async () => socket.emit({ type: 'entry_added', seq: 2 }));
  await act(async () => release());
  await settle();

  expect(said(screen)).toContain('Přišlo během načítání.');
});

it('dočtený záznam, který přepíše běžící načtení dne, se znovu dočte', async () => {
  let release: () => void = () => undefined;
  let day = 0;
  const { screen, socket, client } = await open((request) => {
    if (request.path === ENTRIES_PATH) return { status: 200, body: { entries: [entry(2, 'assistant', 'Nesmí zmizet.')] } };
    day++;
    const snapshot = { status: 200, body: page([entry(1, 'tradesman', 'Haló')]) };

    return day === 1 ? snapshot : new Promise((resolve) => (release = () => resolve(snapshot)));
  });

  await act(async () => void client.refetchQueries());
  await settle();
  await act(async () => socket.emit({ type: 'entry_added', seq: 2 }));
  await act(async () => release());
  await settle();

  expect(said(screen)).toContain('Nesmí zmizet.');
});

it('plná stránka se čte dál', async () => {
  const full = Array.from({ length: 100 }, (_, index) => entry(index + 2, 'assistant', `Věta ${index + 2}`));
  const { screen, server, socket } = await open((request) =>
    request.path === ENTRIES_PATH
      ? { status: 200, body: { entries: request.query.after_seq === '1' ? full : [entry(102, 'assistant', 'Poslední věta.')] } }
      : { status: 200, body: page([entry(1, 'tradesman', 'Haló')]) },
  );

  await act(async () => socket.emit({ type: 'entry_added', seq: 102 }));
  await settle();

  expect(requests(server, 'GET', ENTRIES_PATH).map((request) => request.query.after_seq).slice(0, 2)).toEqual(['1', '101']);
  expect(said(screen)).toContain('Poslední věta.');
});

it('nepovedené dočtení se samo zopakuje', async () => {
  let online = false;
  const { screen, socket } = await open((request) => {
    if (request.path !== ENTRIES_PATH) return { status: 200, body: page([entry(1, 'tradesman', 'Haló')]) };

    return online ? { status: 200, body: { entries: [entry(2, 'assistant', 'Už to došlo.')] } } : 'network';
  });

  vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] });
  await act(async () => socket.emit({ type: 'entry_added', seq: 2 }));
  await act(async () => vi.advanceTimersByTimeAsync(0));
  online = true;
  await act(async () => vi.advanceTimersByTimeAsync(FIRST_RETRY_MS));
  await act(async () => vi.advanceTimersByTimeAsync(100));
  vi.useRealTimers();

  expect(said(screen)).toContain('Už to došlo.');
});

it('text z volání modelu, po kterém žádný záznam nepřijde, nezůstane mluvit', async () => {
  const { screen, socket } = await open(() => ({ status: 200, body: page([entry(1, 'tradesman', 'Haló')]) }));

  vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] });
  await act(async () => socket.emit({ type: 'turn_event', turn_id: 'turn-1', event: { type: 'text_delta', text: 'Podívám se' } }));
  await act(async () => socket.emit({ type: 'turn_event', turn_id: 'turn-1', event: { type: 'done', stop_reason: 'tool_call' } }));
  for (let word = 0; word < 6; word++) await act(async () => vi.advanceTimersByTimeAsync(1_000));
  vi.useRealTimers();

  expect(textsOf(screen)).toEqual(expect.arrayContaining(['Podívám', 'se']));
  expect(textsOf(screen)).toContain('mlčí');
});

it('text dalšího volání modelu se nelepí k předchozímu', async () => {
  const { screen, socket } = await open(() => ({ status: 200, body: page([]) }));

  await act(async () => socket.emit({ type: 'turn_event', turn_id: 'turn-1', event: { type: 'text_delta', text: 'Podívám se.' } }));
  await act(async () => socket.emit({ type: 'turn_event', turn_id: 'turn-1', event: { type: 'done', stop_reason: 'tool_call' } }));
  await act(async () => socket.emit({ type: 'turn_event', turn_id: 'turn-1', event: { type: 'text_delta', text: 'Zítra máš volno' } }));
  await settle();

  expect(said(screen)).toContain('Zítra máš volno');
  expect(said(screen)).not.toContain('Podívám se.Zítra máš volno');
});

it('po obnovení spojení zahodí rozepsaný text', async () => {
  const { screen, socket } = await open(() => ({ status: 200, body: page([]) }));

  await act(async () => socket.emit({ type: 'turn_event', turn_id: 'turn-1', event: { type: 'text_delta', text: 'Zítra' } }));
  await act(async () => socket.opened());
  await settle();

  expect(said(screen)).not.toContain('Zítra');
});

it('návrat z pozadí obnoví spojení hned, přepnutí bez pozadí ne', async () => {
  const { socket } = await open(() => ({ status: 200, body: page([]) }));
  expect(socket.companies).toHaveLength(1);

  await act(async () => setAppState('active'));
  expect(socket.companies).toHaveLength(1);

  await act(async () => setAppState('background'));
  await act(async () => setAppState('active'));

  expect(socket.companies).toHaveLength(2);
  expect(socket.closed).toBe(1);
});

it('novou větu řekne čtečce, až je celá', async () => {
  const { socket } = await open((request) =>
    request.path === ENTRIES_PATH
      ? { status: 200, body: { entries: [entry(2, 'assistant', 'Zítra máš volno.', 'turn-1')] } }
      : { status: 200, body: page([entry(1, 'tradesman', 'Haló')]) },
  );

  await act(async () => socket.emit({ type: 'turn_event', turn_id: 'turn-1', event: { type: 'text_delta', text: 'Zítra ' } }));
  await settle();
  expect(nativeSystem.announcements).toEqual([]);

  await act(async () => socket.emit({ type: 'entry_added', seq: 2 }));
  await settle();
  expect(nativeSystem.announcements).toEqual(['Zítra máš volno.']);
});

it('novou větu řekne čtečce bez značek Markdownu', async () => {
  const { socket } = await open((request) =>
    request.path === ENTRIES_PATH
      ? { status: 200, body: { entries: [entry(2, 'assistant', '- **Pátek**: volno', 'turn-1')] } }
      : { status: 200, body: page([entry(1, 'tradesman', 'Haló')]) },
  );

  await act(async () => socket.emit({ type: 'entry_added', seq: 2 }));
  await settle();
  expect(nativeSystem.announcements).toEqual(['Pátek: volno']);
});

it('po dočtení víc vět po slovech říká jen tu poslední', async () => {
  const { screen, socket } = await open((request) =>
    request.path === ENTRIES_PATH
      ? { status: 200, body: { entries: [entry(2, 'assistant', 'První věta.'), entry(3, 'assistant', 'Druhá věta.')] } }
      : { status: 200, body: page([entry(1, 'tradesman', 'Haló')]) },
  );

  await act(async () => socket.emit({ type: 'entry_added', seq: 3 }));
  await settle();

  expect(textsOf(screen)).toContain('První věta.');
  expect(textsOf(screen)).toEqual(expect.arrayContaining(['Druhá', 'věta.']));
});

it('dokud zpráva odchází, další poslat nejde; po doběhnutí jde a má vlastní ID', async () => {
  let finishFirst: () => void = () => undefined;
  const { screen, server } = await open((request) => {
    if (request.method !== 'PUT') return { status: 200, body: page([]) };
    const body = request.body as { text: string };
    const reply = { status: 200, body: entry(body.text === 'A' ? 1 : 2, 'tradesman', body.text) };

    return body.text === 'A' ? new Promise((resolve) => (finishFirst = () => resolve(reply))) : reply;
  });

  await typeAndSend(screen, 'A');
  await typeAndSend(screen, 'B');
  expect(requests(server, 'PUT', MESSAGES_PATH)).toHaveLength(1);
  expect(byType(screen, 'TextInput')[0]?.props.value).toBe('B');

  await act(async () => finishFirst());
  await settle();
  await tap(byLabel(screen, 'Odeslat'));
  await settle();

  const sends = requests(server, 'PUT', MESSAGES_PATH);
  expect(sends.map((request) => request.body)).toEqual([{ text: 'A' }, { text: 'B' }]);
  expect(new Set(sends.map((request) => request.path)).size).toBe(2);
});

it('smazání textu po neúspěchu schová chybu odeslání', async () => {
  const { screen } = await open((request) => (request.method === 'PUT' ? 'network' : { status: 200, body: page([]) }));

  await typeAndSend(screen, 'Pošli to');
  expect(textsOf(screen)).toContain('Nepodařilo se spojit se serverem. Zkus to znovu.');

  await act(async () => byField(screen)?.props.onChangeText(''));

  expect(textsOf(screen)).not.toContain('Nepodařilo se spojit se serverem. Zkus to znovu.');
});

it('událost během prvního načtení, které selže, obrazovku jednou obnoví', async () => {
  let release: (() => void) | null = null;
  let held = true;
  const { screen, socket, server } = await open(() => {
    if (!held) return { status: 200, body: page([entry(2, 'assistant', 'Odpověď.', 'turn-1')]) };
    held = false;

    return new Promise((resolve) => (release = () => resolve({ status: 500, body: {} })));
  });
  await act(async () => socket.emit({ type: 'entry_added', seq: 2 }));
  await act(async () => (release as (() => void) | null)?.());
  await settle();

  expect(requests(server, 'GET', DAY_PATH)).toHaveLength(2);
  expect(textsOf(screen)).not.toContain('Zkusit znovu');
});

it('druhé klepnutí na Minule během načítání staršího dne nenačte další den', async () => {
  let release: (() => void) | null = null;
  const older = { status: 200, body: page([entry(1, 'tradesman', 'Včera')], { date: '2026-11-05', changes: null, previous_day: { date: '2026-11-04', line: 'Předtím' } as never }) };
  const { screen, server } = await open((request) =>
    request.query.date
      ? new Promise((resolve) => (release = () => resolve(older)))
      : { status: 200, body: page([entry(2, 'tradesman', 'Haló')], { changes: null, previous_day: { date: '2026-11-05', line: 'Včera' } as never }) },
  );
  const tapOlder = () =>
    act(async () => {
      screen
        .queryAll((node) => node.props.accessibilityRole === 'button' && typeof node.props.onPress === 'function')
        .find((node) => textsOf(node).includes('Včera'))
        ?.props.onPress();
    });
  await tapOlder();
  await settle();
  await tapOlder();
  await act(async () => (release as (() => void) | null)?.());
  await settle();

  expect(requests(server, 'GET', DAY_PATH).map((request) => request.query.date).filter(Boolean)).toEqual(['2026-11-05']);
});
