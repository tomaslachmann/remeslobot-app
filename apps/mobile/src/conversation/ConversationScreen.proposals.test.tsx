import { onlineManager, QueryClientProvider, type QueryClient } from '@tanstack/react-query';
import { act } from 'react';
import type { TestInstance } from 'test-renderer';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { offlineMessage } from '@/connectivity/offlineTexts';
import { entry, open, page, PROPOSALS_PATH, requests, settle } from '@/testSupport/conversationScreen';
import { nativeSystem, resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, byType, rerenderNative, tap, textsOf, unmountAll, visibleToReaderOf } from '@/testSupport/renderNative';
import { ConversationScreen } from './ConversationScreen';
import type { ConversationEntry } from './conversationSource';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

beforeEach(() => resetNativeSystem());
afterEach(unmountAll);

const base = { status: 'pending', free_text_field: null, requires_signature: false, created_at: '2026-11-06T09:00:00Z', room_id: null, turn_id: null, appointments: [] };

const appointment = {
  ...base,
  id: 'p-term',
  type: 'question',
  free_text_field: 'text',
  payload: { kind: 'appointment_request', appointment_id: 'a-1', version: 3 },
  answer_options: [{ option: 'confirm' }, { option: 'propose' }, { option: 'decline' }],
};
const approval = {
  ...base,
  id: 'p-reply',
  type: 'approval',
  payload: { text: 'Poslat Novákovi odpověď?', command: { type: 'customer_reply', input: { reply: { text: 'Můžu v pátek v 8:00.', claims: [] } } } },
  answer_options: [{ decision: 'approve' }, { decision: 'decline' }],
};
const notice = { ...base, id: 'p-notice', type: 'notice', payload: { text: 'Horáková poslala novou poptávku.' }, answer_options: [{ acknowledged: true }] };

const ANSWER = (id: string) => `${PROPOSALS_PATH}/${id}/answer`;
const CANCEL = (id: string) => `${PROPOSALS_PATH}/${id}/confirm-cancel`;

type Reply = { status: number; body?: unknown } | 'network' | Promise<{ status: number; body?: unknown }>;

const already = { status: 422, body: { code: 'already_decided', message: 'Už vyřízeno.' } };
const answered = (id: string) => ({ status: 200, body: { proposal_id: id, status: 'answered' } });

/** Rozhovor nad serverem s návrhy `shown()`; zápis obslouží `write`, náhled karty dohod `preview`. */
function conversation(shown: () => unknown[], write: (path: string) => Reply = (path) => answered(path), entries: () => ConversationEntry[] = () => [], preview: () => Reply = () => 'network') {
  return open(
    (request) => {
      if (request.method === 'POST') return write(request.path);
      if (request.path.endsWith('/preview')) return preview();

      return request.path.endsWith('/entries') ? { status: 200, body: { entries: entries().filter((row) => row.seq > Number(request.query.after_seq)) } } : { status: 200, body: page(entries(), { changes: null }) };
    },
    () => ({ status: 200, body: { proposals: shown() } }),
  );
}

const press = async (screen: TestInstance, label: string) => {
  await tap(buttonNamed(screen, label));
  await settle();
};

it('návrh termínu je v rozhovoru s tlačítky Potvrdit, Jiný čas a Odmítnout', async () => {
  const { screen } = await conversation(() => [appointment]);

  expect(buttonNamed(screen, 'Příště se neptat')).toBeUndefined();
  for (const label of ['Potvrdit', 'Jiný čas', 'Odmítnout']) expect(buttonNamed(screen, label)?.props.accessibilityRole).toBe('button');
  expect(textsOf(screen)).toContain('Zákazník chce termín. Potvrdíš mu ho?');
  expect(textsOf(screen)).toContain('Žádost o termín');
});

it.each([
  ['Potvrdit', { option: 'confirm' }],
  ['Jiný čas', { option: 'propose' }],
  ['Odmítnout', { option: 'decline' }],
])('„%s“ odešle odpověď přesně v tvaru volby z výpisu a s klíčem z telefonu', async (label, answer) => {
  const { screen, server } = await conversation(() => [appointment]);

  await press(screen, label);

  const [request, ...others] = requests(server, 'POST', ANSWER('p-term'));
  expect(others).toEqual([]);
  expect(request?.body).toEqual({ answer });
  expect(request?.headers.get('Idempotency-Key')).toMatch(/^uuid-/);
});

const question = (kind: Record<string, unknown>, options: readonly string[]) => ({ ...base, id: 'p-q', type: 'question', free_text_field: 'text', payload: kind, answer_options: options.map((option) => ({ option })) });

it.each([
  ['Uvolnit', 'release', { kind: 'appointment_unconfirmed', appointment_id: 'a-1', version: 2 }, ['release', 'wait']],
  ['Ještě počkat', 'wait', { kind: 'appointment_unconfirmed', appointment_id: 'a-1', version: 2 }, ['release', 'wait']],
  ['Zapamatovat', 'remember', { kind: 'customer_note', text: 'Zvonit dvakrát.' }, ['remember', 'discard']],
  ['Zahodit', 'discard', { kind: 'customer_note', text: 'Zvonit dvakrát.' }, ['remember', 'discard']],
  ['Připomínky dovolím.', 'allow', { kind: 'weekend_reminders' }, ['allow', 'keep']],
  ['Platí i pro ně.', 'keep', { kind: 'weekend_reminders' }, ['allow', 'keep']],
])('otázka: „%s“ pošle volbu %s v tvaru z výpisu', async (label, option, payload, options) => {
  const { screen, server } = await conversation(() => [question(payload, options)]);

  await press(screen, label);

  expect(requests(server, 'POST', ANSWER('p-q')).map(({ body }) => body)).toEqual([{ answer: { option } }]);
});

it('po odpovědi se karta složí do stopy, čtečka se to dozví a seznam se načte znovu', async () => {
  let shown: unknown[] = [appointment];
  const { screen, server } = await conversation(
    () => shown,
    (path) => {
      shown = [];

      return answered(path);
    },
  );
  const lists = requests(server, 'GET', PROPOSALS_PATH).length;

  await press(screen, 'Potvrdit');

  expect(requests(server, 'GET', PROPOSALS_PATH).length).toBeGreaterThan(lists);
  expect(buttonNamed(screen, 'Potvrdit')).toBeUndefined();
  expect(textsOf(screen)).toContain('Tvoje odpověď: Potvrdit');
  expect(nativeSystem.announcements).toContain('Tvoje odpověď: Potvrdit');
});

it('návrh vyřízený jiným telefonem ukáže „Už vyřízeno.“, tlačítka zmizí a čtečka to ohlásí', async () => {
  let shown: unknown[] = [appointment];
  const { screen } = await conversation(
    () => shown,
    () => {
      shown = [];

      return already;
    },
  );

  await press(screen, 'Potvrdit');

  expect(textsOf(screen)).toContain('Už vyřízeno.');
  expect(buttonNamed(screen, 'Odmítnout')).toBeUndefined();
  expect(nativeSystem.announcements).toContain('Už vyřízeno.');
});

it('návrh, který ze seznamu zmizel bez odpovědi odsud, ukáže „Už vyřízeno.“ i bez ťuknutí', async () => {
  let shown: unknown[] = [appointment];
  let stored = [entry(1, 'tradesman', 'Co dnes?')];
  const { screen, socket } = await conversation(
    () => shown,
    undefined,
    () => stored,
  );

  shown = [];
  stored = [...stored, entry(2, 'assistant', 'Hotovo.')];
  await act(async () => socket.emit({ type: 'entry_added', seq: 2 }));
  await settle();

  expect(buttonNamed(screen, 'Potvrdit')).toBeUndefined();
  expect(textsOf(screen)).toContain('Už vyřízeno.');
  expect(nativeSystem.announcements).toContain('Už vyřízeno.');
});

it('„Už vyřízeno.“ neuřízne větu, která právě začala: řadí se za rozběhlou řeč', async () => {
  let shown: unknown[] = [appointment];
  let stored = [entry(1, 'tradesman', 'Co dnes?')];
  const { socket } = await conversation(
    () => shown,
    undefined,
    () => stored,
  );

  shown = [];
  stored = [...stored, entry(2, 'assistant', 'Hotovo.', 'turn-1')];
  await act(async () => socket.emit({ type: 'entry_added', seq: 2 }));
  await settle();

  expect(nativeSystem.announcements).toEqual(['Hotovo.', 'Už vyřízeno.']);
  expect(nativeSystem.queuedAnnouncements).toEqual(['Už vyřízeno.']);
});

it('bez signálu se nic samo neopakuje; další ťuknutí pošle tutéž volbu se stejným klíčem', async () => {
  let reply: Reply = 'network';
  const { screen, server } = await conversation(
    () => [appointment],
    () => reply,
  );

  await press(screen, 'Potvrdit');
  await settle();

  const [first, ...more] = requests(server, 'POST', ANSWER('p-term'));
  expect(more).toEqual([]);
  expect(textsOf(screen)).toContain('Nepodařilo se spojit se serverem. Zkus to znovu.');
  expect(buttonNamed(screen, 'Potvrdit')?.props.disabled).toBe(false);

  reply = answered('p-term');
  await press(screen, 'Potvrdit');

  const second = requests(server, 'POST', ANSWER('p-term'))[1];
  expect(second?.headers.get('Idempotency-Key')).toBe(first?.headers.get('Idempotency-Key'));
  expect(textsOf(screen)).not.toContain('Nepodařilo se spojit se serverem. Zkus to znovu.');
});

it('chyba serveru podrží klíč stejně jako výpadek a ukáže text serveru', async () => {
  let reply: Reply = { status: 503, body: { message: 'Probíhá údržba.' } };
  const { screen, server } = await conversation(
    () => [appointment],
    () => reply,
  );

  await press(screen, 'Potvrdit');
  expect(textsOf(screen)).toContain('Probíhá údržba.');

  reply = answered('p-term');
  await press(screen, 'Potvrdit');

  const [first, second] = requests(server, 'POST', ANSWER('p-term'));
  expect(second?.headers.get('Idempotency-Key')).toBe(first?.headers.get('Idempotency-Key'));
});

it('dohody se mezitím změnily: karta řekne proč, hned se načte znovu a ukáže nový střet', async () => {
  const refused = 'Naše dohody se mezitím změnily, tak jsem tuhle neuložila. Podívej se na ni prosím znovu.';
  let shown: unknown[] = [approval];
  const { screen } = await conversation(
    () => shown,
    () => {
      shown = [{ ...approval, asks_because: 'Máme ale domluveno, že zákazníkům sama nepíšu.', answer_options: ['ask', 'act'].map((decision) => ({ decision: 'approve', crossings: [{ between: ['0', 'v1'], decision }], basis: 'otisk' })) }];

      return { status: 422, body: { code: 'rule_crossing_changed', message: refused } };
    },
  );

  await press(screen, 'Schválit');

  expect(textsOf(screen)).toContain(refused);
  expect(textsOf(screen).join(' ')).toContain('Máme ale domluveno, že zákazníkům sama nepíšu.');
  expect(buttonNamed(screen, 'Jednej sama')).toBeDefined();
});

it('karta s víc dohodami se po odškrtnutí zeptá serveru na náhled a pošle jeho otisk (#2538)', async () => {
  const agreements = { text: 'Mám se tím řídit?', parts: ['Termíny vyřizuj sama.', 'Ve všem se ptej.'].map((says) => ({ says, details: [], holds: false })), notes: [], crossings: [], basis: 'výpis' };
  const PREVIEW = `${PROPOSALS_PATH}/p-reply/preview`;
  const { screen, server } = await conversation(
    () => [{ ...approval, agreements, answer_options: [{ decision: 'approve', basis: 'výpis' }, { decision: 'decline' }] }],
    undefined,
    undefined,
    () => ({ status: 200, body: { ...agreements, basis: 'náhled' } }),
  );

  await press(screen, 'Upravit');
  await tap(byType(screen, 'Pressable').find((node) => node.props.accessibilityLabel === 'Ve všem se ptej.'));
  await settle();
  await press(screen, 'Potvrdit vybrané');

  expect(requests(server, 'GET', PREVIEW).map(({ query }) => query)).toEqual([{ parts: '0' }]);
  expect(requests(server, 'POST', ANSWER('p-reply')).map(({ body }) => body)).toEqual([{ answer: { decision: 'approve', parts: [0], basis: 'náhled' } }]);
});

it('stejný popisek s jiným časem odeslání je nová akce s novým klíčem (#2550)', async () => {
  let at = '2026-11-04T07:00:00Z';
  const { screen, server } = await conversation(
    () => [{ ...approval, answer_options: [{ decision: 'approve', send_at: 'now' }, { decision: 'approve', send_at: at }, { decision: 'decline' }], send_time: { later: { at, spoken: 'zítra v 8:00' }, night: false, too_late: null } }],
    () => {
      at = '2026-11-05T07:00:00Z';

      return { status: 422, body: { code: 'send_time_changed', message: 'Čas odeslání se mezitím změnil. Nic neodešlo. Vyber prosím znovu.' } };
    },
  );

  await press(screen, 'Poslat zítra v 8:00');
  await press(screen, 'Poslat zítra v 8:00');

  const sent = requests(server, 'POST', ANSWER(approval.id));
  expect(sent.map(({ body }) => body)).toEqual(['2026-11-04T07:00:00Z', '2026-11-05T07:00:00Z'].map((send_at) => ({ answer: { decision: 'approve', send_at } })));
  expect(new Set(sent.map(({ headers }) => headers.get('Idempotency-Key'))).size).toBe(2);
});

it('jiná volba po neúspěchu je nová akce s novým klíčem', async () => {
  const { screen, server } = await conversation(
    () => [appointment],
    () => 'network',
  );

  await press(screen, 'Potvrdit');
  await press(screen, 'Odmítnout');

  const [first, second] = requests(server, 'POST', ANSWER('p-term'));
  expect(second?.body).toEqual({ answer: { option: 'decline' } });
  expect(second?.headers.get('Idempotency-Key')).not.toBe(first?.headers.get('Idempotency-Key'));
});

it('během odesílání jsou tlačítka vypnutá a druhé ťuknutí nic neodešle', async () => {
  let finish: (reply: { status: number; body?: unknown }) => void = () => undefined;
  const { screen, server } = await conversation(
    () => [appointment],
    () => new Promise((resolve) => (finish = resolve)),
  );

  await press(screen, 'Potvrdit');

  expect(buttonNamed(screen, 'Potvrdit')?.props.accessibilityState).toEqual(expect.objectContaining({ busy: true }));
  expect(buttonNamed(screen, 'Odmítnout')?.props.disabled).toBe(true);
  await tap(buttonNamed(screen, 'Potvrdit'));
  await tap(buttonNamed(screen, 'Odmítnout'));
  expect(requests(server, 'POST', ANSWER('p-term'))).toHaveLength(1);

  await act(async () => finish(answered('p-term')));
  await settle();
});

it('schválení ukáže, co odejde, jediné schválení a odpověď; odpověď i souhlas jdou v tvaru z výpisu', async () => {
  const { screen, server } = await conversation(() => [approval]);

  expect(textsOf(screen)).toEqual(expect.arrayContaining(['Poslat Novákovi odpověď?', 'Ke schválení', 'Pro zákazníka', 'Můžu v pátek v 8:00.']));

  await press(screen, 'Schválit');
  expect(requests(server, 'POST', ANSWER('p-reply'))[0]?.body).toEqual({ answer: { decision: 'approve' } });
});

it('nabídka zrušení potvrdí zrušení vlastním požadavkem s klíčem a bez těla; odpovědět jde dál', async () => {
  const { screen, server } = await conversation(() => [{ ...approval, status: 'cancel_offered' }]);

  expect(buttonNamed(screen, 'Schválit')).toBeDefined();
  expect(textsOf(screen)).toContain('Čeká to na tebe už přes den. Mám to zrušit?');

  await press(screen, 'Zruš to.');

  const [request] = requests(server, 'POST', CANCEL('p-reply'));
  expect(request?.body).toBeUndefined();
  expect(request?.headers.get('Idempotency-Key')).toMatch(/^uuid-/);
  expect(requests(server, 'POST', ANSWER('p-reply'))).toEqual([]);
});

it('oznámení je vidět v tiché variantě; „Dobře.“ odešle odpověď a karta zmizí', async () => {
  let shown: unknown[] = [notice];
  const { screen, server } = await conversation(
    () => shown,
    (path) => {
      shown = [];

      return answered(path);
    },
  );

  expect(textsOf(screen)).toContain('Horáková poslala novou poptávku.');

  await press(screen, 'Dobře.');

  expect(requests(server, 'POST', ANSWER('p-notice'))[0]?.body).toEqual({ answer: { acknowledged: true } });
  expect(buttonNamed(screen, 'Dobře.')).toBeUndefined();
  expect(textsOf(screen)).not.toContain('Horáková poslala novou poptávku.');
  expect(textsOf(screen)).toContain('Tvoje odpověď: Dobře.');
});

it('strop zpráv: „Dobře.“ odešle hotovou odpověď vlastními slovy a karta se vyřídí jako oznámení', async () => {
  let shown: unknown[] = [question({ kind: 'initiated_limit', local_date: '2026-11-06', limit: 3 }, [])];
  const { screen, server } = await conversation(
    () => shown,
    (path) => {
      shown = [];

      return answered(path);
    },
  );
  const sentence = 'Strop zpráv zákazníkovi (3 za den) byl 6. listopadu plný, další jsem neposlala.';
  expect(textsOf(screen)).toContain(sentence);

  await press(screen, 'Dobře.');

  expect(requests(server, 'POST', ANSWER('p-q')).map(({ body }) => body)).toEqual([{ answer: { text: 'Dobře.' } }]);
  expect(buttonNamed(screen, 'Dobře.')).toBeUndefined();
  expect(textsOf(screen)).not.toContain(sentence);
  expect(textsOf(screen)).toContain('Tvoje odpověď: Dobře.');
});

const relist = async (client: QueryClient) => {
  await act(async () => client.invalidateQueries({ queryKey: ['proposals'] }));
  await settle();
};

it('návrh, který se nikdy neukázal, po zmizení ze seznamu nic neohlásí', async () => {
  let shown: unknown[] = [
    { ...base, id: 'p-kind', type: 'question', payload: { kind: 'quiz' }, answer_options: [{ option: 'a' }] },
    { ...base, id: 'p-new', type: 'poll', payload: {}, answer_options: [] },
  ];
  const { screen, client } = await conversation(() => shown);

  shown = [];
  await relist(client);

  expect(textsOf(screen)).not.toContain('Už vyřízeno.');
  expect(nativeSystem.announcements).toEqual([]);
});

it('návrh zmizí během rozběhlé odpovědi: karta nezmizí, „Už vyřízeno.“ se neukáže a platí odpověď', async () => {
  let finish: (reply: { status: number; body?: unknown }) => void = () => undefined;
  let shown: unknown[] = [appointment];
  const { screen, client } = await conversation(
    () => shown,
    () => new Promise((resolve) => (finish = resolve)),
  );
  await press(screen, 'Potvrdit');

  shown = [];
  await relist(client);

  expect(buttonNamed(screen, 'Odmítnout')?.props.disabled).toBe(true);
  expect(textsOf(screen)).not.toContain('Už vyřízeno.');
  expect(nativeSystem.announcements).not.toContain('Už vyřízeno.');

  await act(async () => finish(answered('p-term')));
  await settle();

  expect(textsOf(screen)).toContain('Tvoje odpověď: Potvrdit');
  expect(nativeSystem.announcements).not.toContain('Už vyřízeno.');
});

it('návrh zmizí během odpovědi, která neprojde: karta zůstane a další ťuknutí nese stejný klíč', async () => {
  let finish: (reply: { status: number; body?: unknown }) => void = () => undefined;
  let shown: unknown[] = [appointment];
  const { screen, client, server } = await conversation(
    () => shown,
    () => new Promise((resolve) => (finish = resolve)),
  );
  await press(screen, 'Potvrdit');
  shown = [];
  await relist(client);

  await act(async () => finish({ status: 503, body: { message: 'Probíhá údržba.' } }));
  await settle();
  expect(textsOf(screen)).toContain('Probíhá údržba.');

  await press(screen, 'Potvrdit');
  const [first, second] = requests(server, 'POST', ANSWER('p-term'));
  expect(second?.headers.get('Idempotency-Key')).toBe(first?.headers.get('Idempotency-Key'));
});

it('změna firmy neukáže „Už vyřízeno.“ za návrh první firmy a nic falešně neohlásí', async () => {
  const OTHER = 'firma-2';
  const { screen, client } = await open(
    (request) => (request.path.endsWith('/proposals') ? { status: 200, body: { proposals: [] } } : { status: 200, body: page([], { changes: null }) }),
    () => ({ status: 200, body: { proposals: [appointment] } }),
  );
  expect(buttonNamed(screen, 'Potvrdit')).toBeDefined();

  await rerenderNative(
    <QueryClientProvider client={client}>
      <ConversationScreen userId="user-1" companyId={OTHER} />
    </QueryClientProvider>,
  );
  await settle();

  expect(buttonNamed(screen, 'Potvrdit')).toBeUndefined();
  expect(textsOf(screen)).not.toContain('Už vyřízeno.');
  expect(nativeSystem.announcements).toEqual([]);
});

it('druh nebo obsah, který aplikace nezná, se přeskočí a ostatní karty zůstanou', async () => {
  const { screen } = await conversation(() => [
    { ...base, id: 'p-new', type: 'poll', payload: {}, answer_options: [] },
    { ...base, id: 'p-kind', type: 'question', payload: { kind: 'quiz' }, answer_options: [{ option: 'a' }] },
    notice,
  ]);

  expect(textsOf(screen).slice(-2)).toEqual(['Horáková poslala novou poptávku.', 'Dobře.']);
  expect(buttonNamed(screen, 'a')).toBeUndefined();
});

it('čtečka čte kartu ve stejném pořadí jako oko: věta, karta, tlačítka', async () => {
  const { screen } = await conversation(() => [appointment]);

  // Seznam je pro čtečku skrytý, dokud nestojí dole; krátký obsah se usadí hned.
  const [list] = byType(screen, 'FlatList');
  await act(async () => {
    list?.props.onLayout({ nativeEvent: { layout: { height: 800 } } });
    list?.props.onContentSizeChange(0, 400);
  });
  const labels = visibleToReaderOf(screen).flatMap((node) => node.props.accessibilityLabel ?? []);
  const place = (label: string) => labels.indexOf(label);

  expect(place('Bára: Zákazník chce termín. Potvrdíš mu ho?')).toBeGreaterThan(-1);
  expect(place('Bára: Zákazník chce termín. Potvrdíš mu ho?')).toBeLessThan(place('Potvrdit'));
  expect(place('Potvrdit')).toBeLessThan(place('Jiný čas'));
  expect(place('Jiný čas')).toBeLessThan(place('Odmítnout'));
});

it('návrh se záznamem stojí pod větou svého tahu, návrh bez záznamu podle času; vyřízený záznam nic neukáže', async () => {
  const ref = (seq: number, proposal: string, turn: string | null): ConversationEntry => ({ ...entry(seq, 'assistant', null, turn), kind: 'proposal_ref', proposal_id: proposal });
  const stored = [entry(1, 'tradesman', 'Co Novák?'), ref(2, 'p-reply', 'turn-1'), entry(3, 'assistant', 'Novák se ptá na pátek.', 'turn-1'), ref(4, 'p-gone', null), entry(5, 'tradesman', 'Dobře.')];
  const { screen } = await conversation(
    () => [notice, approval],
    undefined,
    () => stored,
  );

  const texts = textsOf(screen);
  expect(texts.indexOf('Poslat Novákovi odpověď?')).toBeGreaterThan(texts.indexOf('Novák se ptá na pátek.'));
  expect(texts.indexOf('Poslat Novákovi odpověď?')).toBeLessThan(texts.indexOf('Dobře.'));
  expect(texts.indexOf('Horáková poslala novou poptávku.')).toBeGreaterThan(texts.indexOf('Dobře.'));
});

it('nový záznam rozhovoru načte návrhy znovu; návrh, který přišel až teď, čtečka ohlásí, ten z otevření ne', async () => {
  let shown: unknown[] = [notice];
  let stored = [entry(1, 'tradesman', 'Co dnes?')];
  const { screen, socket, server } = await conversation(
    () => shown,
    undefined,
    () => stored,
  );
  expect(nativeSystem.announcements).not.toContain('Mám pro tebe zprávu.');
  const lists = requests(server, 'GET', PROPOSALS_PATH).length;

  shown = [notice, appointment];
  stored = [...stored, { ...entry(2, 'assistant', null), kind: 'proposal_ref', proposal_id: 'p-term' }];
  await act(async () => socket.emit({ type: 'entry_added', seq: 2 }));
  await settle();

  expect(requests(server, 'GET', PROPOSALS_PATH).length).toBeGreaterThan(lists);
  expect(buttonNamed(screen, 'Potvrdit')).toBeDefined();
  expect(nativeSystem.announcements).toEqual(['Mám na tebe otázku.']);
});

it('když se návrhy nenačtou, obrazovka to řekne a rozhovor zůstane', async () => {
  const { screen } = await open(
    () => ({ status: 200, body: page([entry(1, 'tradesman', 'Ahoj')], { changes: null }) }),
    () => ({ status: 500 }),
  );

  expect(textsOf(screen)).toContain('Ahoj');
  expect(textsOf(screen)).toContain('Něco se pokazilo na naší straně. Zkus to znovu.');
});

const customer = { decision: 'approve', allow: { area: 'messages', for: 'customer' } };
const everyone = { decision: 'approve', allow: { area: 'messages', for: 'everyone' } };
const withScopes = { ...approval, answer_options: [customer, everyone, ...approval.answer_options] };

it('Schválit bez rozbalení nikdy nepovolí oblast ani při opačném pořadí voleb', async () => {
  const { screen, server } = await conversation(() => [withScopes]);
  await press(screen, 'Schválit');
  expect(requests(server, 'POST', ANSWER(approval.id)).map((r) => r.body)).toEqual([{ answer: { decision: 'approve' } }]);
});

it.each([
  ['U tohoto zákazníka se příště neptat', customer],
  ['Příště se neptat u nikoho', everyone],
] as const)('„%s“ potvrdí a povolí jedním požadavkem', async (label, answer) => {
  const { screen, server } = await conversation(() => [withScopes]);
  expect(buttonNamed(screen, label)).toBeUndefined();
  await press(screen, 'Příště se neptat');
  expect(textsOf(screen).join(' ')).toContain('oblast „Zprávy vlastními slovy“ pak budu vyřizovat bez ptaní');
  expect(requests(server, 'POST', ANSWER(approval.id))).toHaveLength(0);
  await press(screen, label);
  expect(requests(server, 'POST', ANSWER(approval.id)).map((r) => r.body)).toEqual([{ answer }]);
});

it('volba, která ukončí jinou dohodu, to na kartě řekne a pošle ji zpátky', async () => {
  const sentence = 'Ve věcech o potvrzení, že jsi zprávu od zákazníka předala, se nejdřív zeptej.';
  const ending = { decision: 'approve', allow: { ...everyone.allow, ends: [sentence] } };
  const { screen, server } = await conversation(() => [{ ...approval, answer_options: [...approval.answer_options, customer, ending] }]);
  await press(screen, 'Příště se neptat');
  expect(textsOf(screen).join(' ')).toContain(`„Příště se neptat u nikoho“ ukončí dohodu „${sentence}“ Když to budeš chtít zrušit`);
  await press(screen, 'Příště se neptat u nikoho');
  expect(requests(server, 'POST', ANSWER(approval.id)).map((r) => r.body)).toEqual([{ answer: ending }]);
});

it('termín nabídne jen rozsah z výpisu a při potvrzování zamkne i rozbalené volby', async () => {
  const option = { option: 'confirm', allow: { area: 'appointments', for: 'everyone' } };
  let finish: (reply: { status: number }) => void = () => undefined;
  const { screen, server } = await conversation(
    () => [{ ...appointment, answer_options: [...appointment.answer_options, option] }],
    () => new Promise((resolve) => (finish = resolve)),
  );
  await press(screen, 'Příště se neptat');
  expect(buttonNamed(screen, 'U tohoto zákazníka se příště neptat')).toBeUndefined();
  await press(screen, 'Příště se neptat u nikoho');
  for (const label of ['Potvrdit', 'Příště se neptat', 'Příště se neptat u nikoho']) expect(buttonNamed(screen, label)?.props.disabled).toBe(true);
  expect(requests(server, 'POST', ANSWER(appointment.id)).map((r) => r.body)).toEqual([{ answer: option }]);
  await act(async () => finish(answered(appointment.id)));
  await settle();
});

it('noční karta: povolení patří k hlavnímu tlačítku (odkladu) a každý rozsah je jednou', async () => {
  const later = { send_at: '2026-11-10T07:00:00Z' };
  const now = { send_at: 'now' };
  const night = [{ decision: 'approve', ...later }, { decision: 'approve', ...now }, { decision: 'decline' }, { ...customer, ...later }, { ...customer, ...now }, { ...everyone, ...later }, { ...everyone, ...now }];
  const { screen, server } = await conversation(() => [{ ...approval, answer_options: night, send_time: { later: { at: later.send_at, spoken: 'ráno v 8:00' }, night: true, too_late: null } }]);
  await press(screen, 'Příště se neptat');
  for (const label of ['U tohoto zákazníka se příště neptat', 'Příště se neptat u nikoho']) {
    expect(byType(screen, 'Pressable').filter((node) => node.props.accessibilityLabel === label)).toHaveLength(1);
  }
  await press(screen, 'Příště se neptat u nikoho');
  expect(requests(server, 'POST', ANSWER(approval.id)).map((r) => r.body)).toEqual([{ answer: { ...everyone, ...later } }]);
});

it('po odkladu zůstane v rozhovoru věta s časem místo „Tvoje odpověď“ (T8)', async () => {
  const at = '2026-11-09T07:00:00Z';
  const { screen, server } = await conversation(() => [{ ...approval, answer_options: [{ decision: 'approve', send_at: 'now' }, { decision: 'approve', send_at: at }, { decision: 'decline' }], send_time: { later: { at, spoken: 'v pondělí v 8:00' }, night: false, too_late: null } }]);
  await press(screen, 'Poslat v pondělí v 8:00');
  expect(requests(server, 'POST', ANSWER(approval.id)).map((r) => r.body)).toEqual([{ answer: { decision: 'approve', send_at: at } }]);
  expect(textsOf(screen)).toContain('Dobře. Odejde v pondělí v 8:00, do té doby to můžeš vrátit.');
});

it('bez signálu šipka i rozbalené volby řeknou čtečce, proč nejdou', async () => {
  const { screen } = await conversation(() => [withScopes]);
  await press(screen, 'Příště se neptat');
  await act(async () => onlineManager.setOnline(false));
  for (const label of ['Schválit', 'Příště se neptat', 'Příště se neptat u nikoho']) {
    expect(buttonNamed(screen, label)?.props).toMatchObject({ disabled: true, accessibilityHint: offlineMessage });
  }
  await act(async () => onlineManager.setOnline(true));
});
