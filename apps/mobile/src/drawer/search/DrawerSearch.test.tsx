import { environmentManager, onlineManager, QueryClientProvider } from '@tanstack/react-query';
import { act } from 'react';
import type { ReactElement } from 'react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { networkFailure } from '@/api/rejection';
import { IDEMPOTENCY_HEADER } from '@/api/idempotency/idempotencyMiddleware';
import { createQueryClient } from '@/query/createQueryClient';
import { COMPANY, settle } from '@/testSupport/conversationScreen';
import { BareDrawerSectionScreen } from '@/testSupport/bareDrawerSection';
import type { Recorded } from '@/testSupport/fakeServer';
import { fakeServices } from '@/testSupport/fakeServices';
import { nativeSystem, resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, byLabel, byType, readableOf, renderNative, tap, textsOf, unmountAll } from '@/testSupport/renderNative';
import { provideServices } from '@/testSupport/servicesMock';
import type { RecordRow } from '../records/recordSource';
import { DrawerSearchScreen } from './result/DrawerSearchScreen';
import type { DrawerSearch } from './result/useDrawerSearch';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

beforeEach(() => {
  resetNativeSystem();
  // Jen interval, kterým se aplikace ptá na průběh; ostatní časovače běží, ať dotazy doběhnou.
  vi.useFakeTimers({ toFake: ['setInterval', 'clearInterval'] });
  // Na Node by TanStack Query měl test za server a opakované čtení by nespustil; v telefonu `window` je.
  environmentManager.setIsServer(() => false);
});
afterEach(async () => {
  await unmountAll();
  vi.useRealTimers();
  environmentManager.setIsServer(() => true);
  onlineManager.setOnline(true);
});

const SEARCHES_PATH = `/companies/${COMPANY}/drawer/searches`;
const DRAWER_PATH = `/companies/${COMPANY}/drawer`;
/** Dnešek firmy ve vstupu do šuplíku: úterý 10. 11. 2026. */
const TODAY = '2026-11-10';
const QUESTION = 'Novák faktury';
const SENTENCE = 'Pavel Novák má tři faktury, jedna je po splatnosti.';
const NOT_FOUND = 'V šuplíku nic takového není.';
const FALLBACK = 'Teď jsem to nedohledala, zkus to říct jinak.';
const RESULT = (id: string) => ({ pathname: '/(app)/companies/[company]/drawer/searches/[search]', params: { company: COMPANY, search: id } });

const record = (address: string, title: string, subtitle: string | null = null, status: string | null = null): RecordRow => ({ address, kind: address.split('/')[0] ?? '', title, subtitle, date: null, status, initial: null, origin: null, job: null });
const novak = record('people/7', 'Pavel Novák', 'Petřiny');
const invoice = record('documents/41', '2026-041', '8. 10. 2026');
/** Zakázka, jak ji Bára četla při odpovědi (#949): zákazník, průběh a bez věty stavu. */
const glance = (rest: Partial<NonNullable<RecordRow['job']>> = {}): RecordRow['job'] => ({
  customer: { address: 'people/7', name: 'Pavel Novák', short_name: 'Novák', initial: 'N', name_forms: null },
  sentence: null,
  progress: { day: 2, days: 3, next_at: '2026-11-11T07:30:00+01:00' },
  quoted_at: null,
  muted: false,
  money: null,
  ...rest,
});
const terrace = { ...record('jobs/3', 'Terasa', 'Novák, Řevnice', 'in_progress'), job: glance() };
const TERRACE_CARD = 'Terasa, Novák, Řevnice, Probíhá, 2. den ze 3, zítra 7:30';
/** Detail zakázky z výsledku hledání nese, odkud přišel, ať ho „Hledání“ vrátí na odpověď. */
const JOB = { pathname: '/(app)/companies/[company]/drawer/jobs/[job]', params: { company: COMPANY, job: '3', from: 'search' } };

const searching = (overrides: Partial<DrawerSearch> = {}): DrawerSearch => ({ id: 'search-1', question: QUESTION, section: 'notebook', state: 'searching', status_text: null, answer: null, ...overrides });
const done = (records: RecordRow[], sentence = SENTENCE) => searching({ state: 'done', answer: { sentence, records } });

type Reply = { status: number; body?: unknown } | 'network';

/** Otevře obrazovku šuplíku nad falešným serverem, který odpovídá podle `reply`. */
async function show(element: ReactElement, reply: (request: Recorded) => Reply | Promise<Reply>) {
  const { server, services } = fakeServices(reply);
  provideServices(services);
  const screen = await renderNative(<QueryClientProvider client={createQueryClient()}>{element}</QueryClientProvider>);
  await settle();

  return { screen, server };
}

type Shown = Awaited<ReturnType<typeof show>>;

/** Přihrádka Zápisník bez obsahu, ať se nečte zápisník; `reply` odpovídá na založení hledání. */
const section = (reply: Parameters<typeof show>[1]) => show(<BareDrawerSectionScreen companyId={COMPANY} name="notebook" />, reply);
/** Výsledek hledání `search-1`; server vrací, co je zrovna v `current.search`. */
async function result(first: DrawerSearch) {
  const current = { search: first };
  const shown = await show(<DrawerSearchScreen companyId={COMPANY} searchId="search-1" />, (request) => ({
    status: 200,
    body: request.path === DRAWER_PATH ? { today: TODAY, recent_days: [], sections: [] } : request.method === 'POST' ? searching({ id: 'search-2', section: current.search.section }) : current.search,
  }));

  return { ...shown, current };
}

const field = ({ screen }: Shown) => byType(screen, 'TextInput')[0];
const write = async (shown: Shown, text: string) => {
  await act(async () => field(shown)?.props.onChangeText(text));
};
const ask = async (shown: Shown, text: string) => {
  await write(shown, text);
  await tap(buttonNamed(shown.screen, 'Odeslat'));
  await settle();
};
const posts = ({ server }: Shown) => server.requests.filter((request) => request.method === 'POST').map(({ path, body, headers }) => ({ path, body, key: headers.get(IDEMPOTENCY_HEADER) }));
/** Čtení hledání v pořadí, jak odešla; vstup do šuplíku (dnešek firmy) mezi nimi není. */
const reads = ({ server }: Shown) => server.requests.filter((request) => request.method === 'GET' && request.path.startsWith(SEARCHES_PATH)).map((request) => request.path);
/** Uplyne čas, po kterém se aplikace zeptá na průběh znovu. */
const elapse = async () => {
  await act(async () => vi.advanceTimersByTime(1000));
  await settle();
};
const heard = ({ screen }: Shown) => readableOf(screen).map((node) => node.props.accessibilityLabel);

it('otázka z přihrádky jde Báře s touhle přihrádkou; dokud je na cestě, lišta říká „Hledám v Zápisníku…“ a nejde do ní psát', async () => {
  let arrive: (reply: Reply) => void = () => undefined;
  const shown = await section(() => new Promise<Reply>((resolve) => (arrive = resolve)));

  await ask(shown, QUESTION);

  expect(posts(shown)).toEqual([{ path: SEARCHES_PATH, body: { question: QUESTION, section: 'notebook' }, key: 'uuid-1' }]);
  expect(textsOf(shown.screen)).toContain('Hledám v Zápisníku…');
  expect(nativeSystem.announcements).toEqual(['Hledám v Zápisníku…']);
  expect(field(shown)).toBeUndefined();
  expect(nativeSystem.navigations).toEqual([]);

  await act(async () => arrive({ status: 200, body: searching() }));
  await settle();

  expect(nativeSystem.navigations).toEqual([{ method: 'push', href: RESULT('search-1') }]);
  expect(field(shown)?.props.value).toBe('');
});

it('založené hledání je v cache dřív, než se otevře jeho obrazovka', async () => {
  const client = createQueryClient();
  const navigationsWhenKept: number[] = [];
  const setQueryData = client.setQueryData.bind(client);
  client.setQueryData = ((...args: Parameters<typeof setQueryData>) => {
    navigationsWhenKept.push(nativeSystem.navigations.length);

    return setQueryData(...args);
  }) as typeof client.setQueryData;
  const { server, services } = fakeServices(() => ({ status: 200, body: searching() }));
  provideServices(services);
  const screen = await renderNative(
    <QueryClientProvider client={client}>
      <BareDrawerSectionScreen companyId={COMPANY} name="notebook" />
    </QueryClientProvider>,
  );
  await settle();

  await ask({ screen, server }, QUESTION);

  expect(navigationsWhenKept).toEqual([0]);
  expect(nativeSystem.navigations).toEqual([{ method: 'push', href: RESULT('search-1') }]);
});

it('bez signálu lišta nic nepřijme a otázka se neodešle ani nezařadí; po připojení jde poslat', async () => {
  const shown = await section(() => ({ status: 200, body: searching() }));
  await write(shown, QUESTION);
  await act(async () => onlineManager.setOnline(false));

  expect([field(shown)?.props.editable, buttonNamed(shown.screen, 'Odeslat')?.props.disabled]).toEqual([false, true]);
  await act(async () => field(shown)?.props.onSubmitEditing());
  await settle();
  expect(posts(shown)).toEqual([]);

  await act(async () => onlineManager.setOnline(true));
  await settle();
  expect(posts(shown)).toEqual([]);

  await tap(buttonNamed(shown.screen, 'Odeslat'));
  await settle();
  expect(posts(shown)).toHaveLength(1);
});

it('když otázka po cestě spadne, Bára to řekne a otázka zůstane v poli; táž otázka nese stejný klíč, změněná nový', async () => {
  const replies: Reply[] = ['network', 'network', { status: 200, body: searching() }];
  const shown = await section(() => replies.shift() ?? 'network');

  await ask(shown, QUESTION);

  expect(textsOf(shown.screen)).toContain(networkFailure.message);
  expect(field(shown)?.props.value).toBe(QUESTION);
  expect(nativeSystem.navigations).toEqual([]);

  await tap(buttonNamed(shown.screen, 'Odeslat'));
  await settle();
  await ask(shown, 'Novák faktury 2026');

  expect(posts(shown).map(({ body, key }) => [body, key])).toEqual([
    [{ question: QUESTION, section: 'notebook' }, 'uuid-1'],
    [{ question: QUESTION, section: 'notebook' }, 'uuid-1'],
    [{ question: 'Novák faktury 2026', section: 'notebook' }, 'uuid-2'],
  ]);
  expect(textsOf(shown.screen)).not.toContain(networkFailure.message);
  expect(nativeSystem.navigations).toEqual([{ method: 'push', href: RESULT('search-1') }]);
});

it('odmítnutou otázku řekne lišta větou ze serveru a další pokus je nová akce', async () => {
  const refused = { status: 422, body: { message: 'Otázka je moc dlouhá.', errors: { question: ['Otázka je moc dlouhá.'] } } };
  const shown = await section(() => refused);

  await ask(shown, QUESTION);
  await tap(buttonNamed(shown.screen, 'Odeslat'));
  await settle();

  expect(textsOf(shown.screen)).toContain('Otázka je moc dlouhá.');
  expect(posts(shown).map(({ key }) => key)).toEqual(['uuid-1', 'uuid-2']);
});

it('dokud Bára hledá, výsledek ukazuje otázku a lišta větu přihrádky, pak to, co řekne Bára; aplikace se ptá znovu', async () => {
  const shown = await result(searching());

  expect(heard(shown)).toEqual([`Ty: ${QUESTION}`]);
  expect(textsOf(shown.screen)).toEqual(['Šuplík', QUESTION, 'Hledám v Zápisníku…']);
  expect(field(shown)).toBeUndefined();

  shown.current.search = searching({ status_text: 'Dívám se na faktury Nováka.' });
  await elapse();

  expect(textsOf(shown.screen)).toEqual(['Šuplík', QUESTION, 'Dívám se na faktury Nováka.']);
  expect(nativeSystem.announcements).toEqual(['Hledám v Zápisníku…', 'Dívám se na faktury Nováka.']);
  expect(reads(shown)).toEqual([`${SEARCHES_PATH}/search-1`, `${SEARCHES_PATH}/search-1`]);
});

it('odpověď je věta Báry a pod ní záznamy v pořadí ze serveru; čtečka čte otázku, větu a řádky a aplikace se dál neptá', async () => {
  const shown = await result(searching());
  shown.current.search = done([novak, invoice]);
  await elapse();

  expect(heard(shown)).toEqual([`Ty: ${QUESTION}`, `Bára: ${SENTENCE}`, 'Pavel Novák, Petřiny', '2026-041, 8. 10. 2026']);
  expect(nativeSystem.announcements).toEqual(['Hledám v Zápisníku…', SENTENCE]);
  expect(field(shown)?.props.editable).toBe(true);

  await elapse();
  await elapse();

  expect(reads(shown)).toHaveLength(2);
});

it('když Bára nic nenajde, je tu jen její věta „V šuplíku nic takového není.“, jednou na obrazovce i pro čtečku, a žádné řádky', async () => {
  const shown = await result(done([], NOT_FOUND));

  expect(textsOf(shown.screen)).toEqual(['Šuplík', QUESTION, NOT_FOUND]);
  expect(heard(shown)).toEqual([`Ty: ${QUESTION}`, `Bára: ${NOT_FOUND}`]);
  expect(nativeSystem.announcements).toEqual([NOT_FOUND]);
});

it('když to Bára nedohledala, je tu jen její věta a jde se zeptat znovu', async () => {
  const shown = await result(searching({ state: 'failed', answer: { sentence: FALLBACK, records: [] } }));

  expect(heard(shown)).toEqual([`Ty: ${QUESTION}`, `Bára: ${FALLBACK}`]);
  expect(field(shown)?.props.editable).toBe(true);
});

it('zrušené hledání nemá odpověď: zůstane otázka, jde se zeptat znovu a aplikace se dál neptá', async () => {
  const shown = await result(searching({ state: 'cancelled' }));
  await elapse();

  expect(heard(shown)).toEqual([`Ty: ${QUESTION}`]);
  expect(nativeSystem.announcements).toEqual([]);
  expect(field(shown)?.props.editable).toBe(true);
  expect(reads(shown)).toHaveLength(1);
});

const CANCEL_PATH = `${SEARCHES_PATH}/search-1/cancel`;
const cancelButton = (shown: Shown) => buttonNamed(shown.screen, 'Zrušit hledání');

/** Výsledek hledání, jehož zrušení server vyřizuje podle `onCancel`; čtení vrací `current.search`. */
async function cancelling(onCancel: (request: Recorded) => Reply | Promise<Reply>) {
  const current = { search: searching() };
  const shown = await show(<DrawerSearchScreen companyId={COMPANY} searchId="search-1" />, (request) => (request.path === CANCEL_PATH ? onCancel(request) : { status: 200, body: current.search }));

  return { ...shown, current };
}

it('křížek v liště hledání zruší: jde jen jednou, lišta se vrátí do klidu a aplikace se dál neptá', async () => {
  let reply: (value: Reply) => void = () => undefined;
  const shown = await cancelling(() => new Promise<Reply>((resolve) => (reply = resolve)));

  expect(field(shown)).toBeUndefined();
  await tap(cancelButton(shown));
  await tap(cancelButton(shown));
  await settle();

  expect(posts(shown)).toEqual([{ path: CANCEL_PATH, body: undefined, key: expect.any(String) }]);
  expect(cancelButton(shown)?.props.accessibilityState).toEqual({ disabled: true });

  await act(async () => reply({ status: 200, body: searching({ state: 'cancelled' }) }));
  await settle();
  await elapse();

  expect(heard(shown)).toEqual([`Ty: ${QUESTION}`]);
  expect(field(shown)?.props.editable).toBe(true);
  expect(cancelButton(shown)).toBeUndefined();
  expect(reads(shown)).toHaveLength(1);
  expect(nativeSystem.announcements).toEqual(['Hledám v Zápisníku…', 'Hledání zrušeno.']);
});

it('čtení, které začalo před zrušením, stav „zrušeno“ nepřepíše, ani když dorazí až po odpovědi na zrušení', async () => {
  let lateRead: (value: Reply) => void = () => undefined;
  let reads = 0;
  const shown = await show(<DrawerSearchScreen companyId={COMPANY} searchId="search-1" />, (request) => {
    if (request.path === CANCEL_PATH) return { status: 200, body: searching({ state: 'cancelled' }) };
    reads += 1;

    return reads === 2 ? new Promise<Reply>((resolve) => (lateRead = resolve)) : { status: 200, body: searching() };
  });

  await elapse();
  await tap(cancelButton(shown));
  await settle();
  await act(async () => lateRead({ status: 200, body: searching() }));
  await settle();
  await elapse();

  expect(cancelButton(shown)).toBeUndefined();
  expect(field(shown)?.props.editable).toBe(true);
  expect(nativeSystem.announcements).toEqual(['Hledám v Zápisníku…', 'Hledání zrušeno.']);
});

it('bez signálu křížek nejde ťuknout a nic se neodešle', async () => {
  const shown = await cancelling(() => ({ status: 200, body: searching({ state: 'cancelled' }) }));
  await act(async () => onlineManager.setOnline(false));

  expect(cancelButton(shown)?.props.accessibilityState).toEqual({ disabled: true });
  await tap(cancelButton(shown));

  expect(posts(shown)).toEqual([]);
});

it('když hledání mezitím skončilo, zrušení ho nezmění a ukáže se odpověď, kterou Bára podala', async () => {
  const shown = await cancelling(() => ({ status: 200, body: done([novak]) }));

  await tap(cancelButton(shown));
  await settle();

  expect(heard(shown)).toEqual([`Ty: ${QUESTION}`, `Bára: ${SENTENCE}`, 'Pavel Novák, Petřiny']);
  expect(cancelButton(shown)).toBeUndefined();
});

it('když se hledání zrušit nepovede, lišta to řekne a hledání běží dál; další ťuknutí nese stejný klíč', async () => {
  const replies: Reply[] = ['network', { status: 200, body: searching({ state: 'cancelled' }) }];
  const shown = await cancelling(() => replies.shift() ?? 'network');

  await tap(cancelButton(shown));
  await settle();

  expect(textsOf(shown.screen)).toContain(networkFailure.message);
  expect(cancelButton(shown)?.props.accessibilityState).toEqual({ disabled: false });
  expect(field(shown)).toBeUndefined();

  await tap(cancelButton(shown));
  await settle();

  const [first, second] = posts(shown).map(({ key }) => key);
  expect(posts(shown)).toHaveLength(2);
  expect(second).toBe(first);
  expect(textsOf(shown.screen)).not.toContain(networkFailure.message);
  expect(field(shown)?.props.editable).toBe(true);
});

it('odmítnuté zrušení řekne lišta větou ze serveru a další pokus je nová akce', async () => {
  const shown = await cancelling(() => ({ status: 422, body: { message: 'Hledání už nejde zrušit.', code: 'conflict' } }));

  await tap(cancelButton(shown));
  await settle();
  await tap(cancelButton(shown));
  await settle();

  const [first, second] = posts(shown).map(({ key }) => key);
  expect(textsOf(shown.screen)).toContain('Hledání už nejde zrušit.');
  expect(posts(shown)).toHaveLength(2);
  expect(second).not.toBe(first);
});

it('nalezená zakázka je karta jako v přihrádce; čtečka ji čte jako oko, v pořadí, jak ji Bára dala, a nic se nezkracuje', async () => {
  const shown = await result(done([novak, terrace, invoice]));

  expect(heard(shown)).toEqual([`Ty: ${QUESTION}`, `Bára: ${SENTENCE}`, 'Pavel Novák, Petřiny', TERRACE_CARD, '2026-041, 8. 10. 2026']);
  const words = ['Terasa', 'Novák, Řevnice', 'Probíhá', '2. den ze 3 · zítra 7:30'];
  const cardTexts = byType(shown.screen, 'Text').filter((text) => words.includes(text.props.children));
  expect(cardTexts.map((text) => [text.props.children, text.props.numberOfLines])).toEqual(words.map((word) => [word, undefined]));
});

it('ťuknutí na kartu zakázky otevře její detail s cestou zpátky na hledání, jen jednou; ani „Šuplík“ hned po něm už nic nepošle', async () => {
  const shown = await result(done([terrace, novak]));

  await tap(buttonNamed(shown.screen, TERRACE_CARD));
  await tap(buttonNamed(shown.screen, TERRACE_CARD));
  await tap(buttonNamed(shown.screen, 'Zpět do šuplíku'));

  expect(nativeSystem.navigations).toEqual([{ method: 'navigate', href: JOB }]);
});

it('karta ukazuje zakázku, jak byla při odpovědi: ztlumená nabídka je bez odznaku a řekne, kdy odešla', async () => {
  const quote = { ...record('jobs/3', 'Plot', 'Novák', 'quoted'), job: glance({ sentence: 'waiting_on_customer', progress: null, quoted_at: '2026-10-22T09:00:00+02:00', muted: true }) };
  const shown = await result(done([quote]));

  expect(heard(shown)).toContain('Plot, Novák, nabídka 22. 10., bez odpovědi');
});

it('zakázka z odpovědi uložené před #949 (bez `job`) je karta se slovem stavu a otevře detail', async () => {
  const shown = await result(done([record('jobs/3', 'Terasa', 'Novák, Řevnice', 'in_progress')]));

  await tap(buttonNamed(shown.screen, 'Terasa, Novák, Řevnice, Probíhá'));

  expect(nativeSystem.navigations).toEqual([{ method: 'navigate', href: JOB }]);
});

it('zakázka se stavem, který aplikace nezná, slovo nemá a detail otevře', async () => {
  const shown = await result(done([record('jobs/3', 'Terasa', null, 'paused')]));

  await tap(buttonNamed(shown.screen, 'Terasa'));

  expect(nativeSystem.navigations).toEqual([{ method: 'navigate', href: JOB }]);
});

it('ťuknutí na nalezeného člověka otevře jeho detail s cestou zpátky na hledání', async () => {
  const shown = await result(done([novak]));

  await tap(buttonNamed(shown.screen, 'Pavel Novák, Petřiny'));

  expect(nativeSystem.navigations).toEqual([{ method: 'navigate', href: { pathname: '/(app)/companies/[company]/drawer/people/[person]', params: { company: COMPANY, person: '7', from: 'search' } } }]);
});

it.each([
  ['druhu, který detail ještě nemá', invoice, '2026-041, 8. 10. 2026'],
  ['druhu, který aplikace nezná', record('warehouse/2', 'Prkna modřín', '14 m²', 'in_stock'), 'Prkna modřín, 14 m²'],
])('záznam %s nic neshodí: ukáže se a přečte, ale není tlačítko a nikam nevede', async (_what, row, label) => {
  const shown = await result(done([row]));
  const line = byLabel(shown.screen, label);

  expect(line).toBeDefined();
  expect([line?.props.accessibilityRole, line?.props.onPress]).toEqual([undefined, undefined]);
  expect(byType(shown.screen, 'Icon').map((icon) => icon.props.name)).not.toContain('chevron');
});

it.each([null, 'warehouse'])('u otázky mimo přihrádku, kterou aplikace zná (%s), lišta říká „Hledám v šuplíku…“', async (name) => {
  const shown = await result(searching({ section: name }));

  expect(textsOf(shown.screen)).toEqual(['Šuplík', QUESTION, 'Hledám v šuplíku…']);
});

it('další otázka z výsledku se ptá z téže přihrádky a nový výsledek ten starý nahradí', async () => {
  const shown = await result(done([invoice]));

  await ask(shown, 'a loni?');

  expect(posts(shown)).toEqual([{ path: SEARCHES_PATH, body: { question: 'a loni?', section: 'notebook' }, key: 'uuid-1' }]);
  expect(nativeSystem.navigations).toEqual([{ method: 'replace', href: RESULT('search-2') }]);
});

it('bez signálu se aplikace na průběh neptá; po připojení se zeptá sama', async () => {
  const shown = await result(searching());
  await act(async () => onlineManager.setOnline(false));
  await elapse();
  await elapse();

  expect(reads(shown)).toHaveLength(1);

  shown.current.search = done([invoice]);
  await act(async () => onlineManager.setOnline(true));
  await settle();

  expect(heard(shown)).toContain(`Bára: ${SENTENCE}`);
});

it('hledání, které server nevydá, řekne větou ze serveru, jde zkusit znovu a lištu neukáže', async () => {
  const shown = await show(<DrawerSearchScreen companyId={COMPANY} searchId="search-9" />, () => ({ status: 404, body: { message: 'Tohle tu není.' } }));

  expect(textsOf(shown.screen)).toEqual(['Šuplík', 'Tohle tu není.', 'Zkusit znovu']);
  expect(field(shown)).toBeUndefined();

  await tap(buttonNamed(shown.screen, 'Zkusit znovu'));
  await settle();

  expect(reads(shown)).toEqual([`${SEARCHES_PATH}/search-9`, `${SEARCHES_PATH}/search-9`]);
});

it('„Šuplík“ řekne čtečce, kam vede, a vede do celého šuplíku téže firmy, jen jednou', async () => {
  const shown = await result(done([invoice]));

  await tap(buttonNamed(shown.screen, 'Zpět do šuplíku'));
  await tap(buttonNamed(shown.screen, 'Zpět do šuplíku'));

  expect(nativeSystem.navigations).toEqual([{ method: 'dismissTo', href: { pathname: '/(app)/companies/[company]/drawer/all', params: { company: COMPANY } } }]);
});
