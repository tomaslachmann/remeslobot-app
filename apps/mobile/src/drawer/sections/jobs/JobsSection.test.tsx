import { onlineManager, QueryClientProvider } from '@tanstack/react-query';
import { act } from 'react';
import type { ReactElement } from 'react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { networkFailure } from '@/api/rejection';
import { createQueryClient } from '@/query/createQueryClient';
import { COMPANY, settle } from '@/testSupport/conversationScreen';
import type { Recorded } from '@/testSupport/fakeServer';
import { fakeServices } from '@/testSupport/fakeServices';
import { nativeSystem, resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, byLabel, byType, readableOf, renderNative, tap, textsOf, unmountAll } from '@/testSupport/renderNative';
import { provideServices } from '@/testSupport/servicesMock';
import type { RecordPage, RecordRow } from '../../records/recordSource';
import { DrawerSectionScreen } from '../../section/DrawerSectionScreen';
import { WholeDrawerScreen } from '../../whole/WholeDrawerScreen';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

beforeEach(() => resetNativeSystem());
afterEach(async () => {
  await unmountAll();
  onlineManager.setOnline(true);
});

const RECORDS_PATH = `/companies/${COMPANY}/drawer/records`;
const MORE = 'Ukázat další';
const RETRY = 'Zkusit znovu';
const MORE_FAILED = 'Další zakázky se mi teď nepovedlo načíst. Ty, co vidíš, tu zůstávají.';
const EMPTY_OPEN = 'Zatím tu žádná zakázka není. Řekni mi, na čem děláš nebo co tě čeká, a založím ji.';
const EMPTY_CLOSED = 'Zatím tu žádná hotová zakázka není. Až některou zakázku uzavřeme, najdeš ji tady, i tu, která nedopadla.';

const job = (id: number, title: string, status: string | null, subtitle: string | null = null): RecordRow => ({
  address: `jobs/${id}`,
  kind: 'jobs',
  title,
  subtitle,
  date: '2026-11-09T08:00:00+01:00',
  status,
  initial: null,
  origin: null,
  job: null,
});
const page = (items: RecordRow[], next_cursor: string | null = null, count = items.length): RecordPage => ({ items, count, next_cursor });

const vinyl = job(3, 'Pokládka vinylu', 'in_progress', 'Svoboda, Bubeneč');
const floor = job(2, 'Podlaha 2026', 'quoted', 'Horáková');
const kitchen = job(1, 'Obhlídka kuchyně', 'enquiry');

type Reply = { status: number; body?: unknown } | 'network';

/** Otevře obrazovku šuplíku nad falešným serverem, který odpovídá podle `reply`. */
async function show(element: ReactElement, reply: (request: Recorded) => Reply | Promise<Reply>) {
  const { server, services } = fakeServices(reply);
  provideServices(services);
  const client = createQueryClient();
  const screen = await renderNative(<QueryClientProvider client={client}>{element}</QueryClientProvider>);
  await settle();

  return { screen, server, client };
}

/** Přihrádka Zakázky; `reply` odpovídá na výpis zakázek. */
const open = (reply: Parameters<typeof show>[1]) => show(<DrawerSectionScreen companyId={COMPANY} name="jobs" />, reply);

type Shown = Awaited<ReturnType<typeof open>>;
const asked = ({ server }: Shown) => server.requests.map(({ method, path, query }) => ({ method, path, query }));
/** Kurzory čtení rozdělaných v pořadí, jak odešla; první stránka kurzor nemá. */
const openCursors = (shown: Shown) =>
  asked(shown)
    .filter(({ query }) => query['filters[state]'] === 'open')
    .map(({ query }) => query.cursor);
const read = (query: Record<string, string>) => ({ method: 'GET', path: RECORDS_PATH, query: { kind: 'jobs', ...query } });
const rows = ({ screen }: Shown) => readableOf(screen).map((node) => node.props.accessibilityLabel);
const chosen = ({ screen }: Shown) =>
  byType(screen, 'Pressable')
    .filter((node) => node.props.accessibilityRole === 'radio')
    .map((node) => [node.props.accessibilityLabel, node.props.accessibilityState.checked]);
const switchTo = async (shown: Shown, label: string) => {
  await tap(byLabel(shown.screen, label));
  await settle();
};
/** Odpovídá podle filtru `state`, ať test nezávisí na pořadí požadavků; pohled, který test neuvádí, je prázdný. */
const serving = (byState: Record<string, RecordPage>) => (request: Recorded) => ({ status: 200, body: byState[request.query['filters[state]'] ?? ''] ?? page([]) });
const BOTH_VIEWS = [read({ 'filters[state]': 'open' }), read({ 'filters[state]': 'closed' })];

it('otevře se na rozdělaných a řádek řekne název, zákazníka s místem a slovo stavu', async () => {
  const shown = await open(serving({ open: page([vinyl, floor, kitchen]) }));

  expect(chosen(shown)).toEqual([['Rozdělané · 3', true], ['Hotové · 0', false]]);
  expect(rows(shown)).toEqual(['Pokládka vinylu, Svoboda, Bubeneč, Probíhá', 'Podlaha 2026, Horáková, Nabídnuto', 'Obhlídka kuchyně, Poptávka']);
  expect(textsOf(shown.screen)).toEqual(['Šuplík', 'Zakázky', 'Rozdělané · 3', 'Hotové · 0', 'Pokládka vinylu', 'Svoboda, Bubeneč', 'Probíhá', 'Podlaha 2026', 'Horáková', 'Nabídnuto', 'Obhlídka kuchyně', 'Poptávka']);
});

it('přepínač pro čtečku řekne, co se přepíná', async () => {
  const { screen } = await open(serving({ open: page([vinyl]) }));

  expect(byLabel(screen, 'Které zakázky chceš vidět')?.props.accessibilityRole).toBe('radiogroup');
});

it('přepínač u každého pohledu řekne počet zakázek ze serveru, i těch na dalších stránkách; oba pohledy čte hned při otevření', async () => {
  const shown = await open(serving({ open: page([vinyl], 'cursor-2', 3), closed: page([job(9, 'Koupelna', 'completed')], 'cursor-9', 41) }));

  expect(asked(shown)).toEqual(BOTH_VIEWS);
  expect(chosen(shown)).toEqual([['Rozdělané · 3', true], ['Hotové · 41', false]]);

  await switchTo(shown, 'Hotové · 41');

  expect(chosen(shown)).toEqual([['Rozdělané · 3', false], ['Hotové · 41', true]]);
});

it('pohled, který se nenačetl, je v přepínači bez počtu a po přepnutí to přihrádka řekne', async () => {
  const shown = await open((request) => (request.query['filters[state]'] === 'open' ? { status: 200, body: page([vinyl]) } : 'network'));

  expect(chosen(shown)).toEqual([['Rozdělané · 1', true], ['Hotové', false]]);
  expect(textsOf(shown.screen)).not.toContain(networkFailure.message);

  await switchTo(shown, 'Hotové');

  expect(textsOf(shown.screen)).toContain(networkFailure.message);
  expect(buttonNamed(shown.screen, RETRY)).toBeDefined();
});

it('„Hotové“ čte uzavřené zakázky; ztracená a zrušená jsou mezi nimi se svým slovem', async () => {
  const shown = await open(serving({ open: page([vinyl]), closed: page([job(9, 'Koupelna', 'completed'), job(8, 'Terasa', 'lost'), job(7, 'Plot', 'cancelled')]) }));

  await switchTo(shown, 'Hotové · 3');

  expect(rows(shown)).toEqual(['Koupelna, Dokončeno', 'Terasa, Ztraceno', 'Plot, Zrušeno']);
});

it('návrat na „Rozdělané“ ukáže rozdělané znovu', async () => {
  const shown = await open(serving({ open: page([vinyl]), closed: page([job(9, 'Koupelna', 'completed')]) }));

  await switchTo(shown, 'Hotové · 1');
  await switchTo(shown, 'Rozdělané · 1');

  expect(rows(shown)).toEqual(['Pokládka vinylu, Svoboda, Bubeneč, Probíhá']);
});

it('řádky jsou v pořadí ze serveru, aplikace je neřadí', async () => {
  const shown = await open(serving({ open: page([kitchen, vinyl, floor]) }));

  expect(rows(shown)).toEqual(['Obhlídka kuchyně, Poptávka', 'Pokládka vinylu, Svoboda, Bubeneč, Probíhá', 'Podlaha 2026, Horáková, Nabídnuto']);
});

it('ťuknutí na řádek otevře detail té zakázky; jen jednou', async () => {
  const { screen } = await open(serving({ open: page([vinyl, floor]) }));
  const row = byLabel(screen, 'Podlaha 2026, Horáková, Nabídnuto');

  expect(row?.props.accessibilityRole).toBe('button');
  await tap(row);
  await tap(row);

  expect(nativeSystem.navigations).toEqual([{ method: 'navigate', href: { pathname: '/(app)/companies/[company]/drawer/jobs/[job]', params: { company: COMPANY, job: '2' } } }]);
});

it('stav, který aplikace nezná, a řádek bez stavu zůstanou bez slova', async () => {
  const shown = await open(serving({ open: page([job(5, 'Střecha', 'on_hold', 'Malý'), job(4, 'Komín', null)]) }));

  expect(rows(shown)).toEqual(['Střecha, Malý', 'Komín']);
});

it('bez rozdělaných Bára řekne, jak zakázka vznikne; bez hotových, že se tu objeví uzavřené', async () => {
  const shown = await open(serving({ open: page([]), closed: page([]) }));

  expect(rows(shown)).toEqual([EMPTY_OPEN]);

  await switchTo(shown, 'Hotové · 0');

  expect(rows(shown)).toEqual([EMPTY_CLOSED]);
  expect(buttonNamed(shown.screen, MORE)).toBeUndefined();
});

it('„Ukázat další“ je jen s další stránkou: načte ji kurzorem se stejným filtrem a řádky přidá za načtené', async () => {
  const pages: Record<string, RecordPage> = { first: page([vinyl, floor], 'cursor-2', 3), 'cursor-2': page([kitchen], null, 3) };
  const shown = await open((request) => ({ status: 200, body: pages[request.query.cursor ?? 'first'] }));

  expect(rows(shown)).toEqual(['Pokládka vinylu, Svoboda, Bubeneč, Probíhá', 'Podlaha 2026, Horáková, Nabídnuto']);

  await tap(buttonNamed(shown.screen, MORE));
  await settle();

  expect(asked(shown)).toEqual([...BOTH_VIEWS, read({ 'filters[state]': 'open', cursor: 'cursor-2' })]);
  expect(rows(shown)).toEqual(['Pokládka vinylu, Svoboda, Bubeneč, Probíhá', 'Podlaha 2026, Horáková, Nabídnuto', 'Obhlídka kuchyně, Poptávka']);
  expect(buttonNamed(shown.screen, MORE)).toBeUndefined();
});

it('dvojí ťuknutí na „Ukázat další“ pošle další stránku jen jednou a tlačítko mezitím řekne, že pracuje', async () => {
  let release: (reply: Reply) => void = () => undefined;
  const shown = await open((request) => (request.query.cursor ? new Promise<Reply>((resolve) => (release = resolve)) : { status: 200, body: page([vinyl], 'cursor-2', 2) }));

  await tap(buttonNamed(shown.screen, MORE));
  await tap(buttonNamed(shown.screen, MORE));
  await settle();

  expect(buttonNamed(shown.screen, MORE)?.props.accessibilityState).toEqual({ disabled: true, busy: true });

  release({ status: 200, body: page([floor], null, 2) });
  await settle();

  expect(asked(shown).filter(({ query }) => query.cursor !== undefined)).toHaveLength(1);
  expect(rows(shown)).toEqual(['Pokládka vinylu, Svoboda, Bubeneč, Probíhá', 'Podlaha 2026, Horáková, Nabídnuto']);
});

it('když další stránka spadne, Bára to řekne u tlačítka i čtečce, řádky zůstanou a „Zkusit znovu“ načte jen tu další stránku', async () => {
  let next: Reply = 'network';
  const shown = await open((request) => (request.query.cursor ? next : { status: 200, body: page([vinyl, floor], 'cursor-2', 3) }));

  await tap(buttonNamed(shown.screen, MORE));
  await settle();

  expect(textsOf(shown.screen).slice(-2)).toEqual([MORE_FAILED, RETRY]);
  expect(textsOf(shown.screen)).not.toContain(networkFailure.message);
  expect(nativeSystem.announcements).toEqual([MORE_FAILED]);
  expect(buttonNamed(shown.screen, MORE)).toBeUndefined();
  expect(rows(shown)).toEqual(['Pokládka vinylu, Svoboda, Bubeneč, Probíhá', 'Podlaha 2026, Horáková, Nabídnuto']);

  next = { status: 200, body: page([kitchen], null, 3) };
  await tap(buttonNamed(shown.screen, RETRY));
  await settle();

  expect(openCursors(shown)).toEqual([undefined, 'cursor-2', 'cursor-2']);
  expect(textsOf(shown.screen)).not.toContain(MORE_FAILED);
  expect(buttonNamed(shown.screen, RETRY)).toBeUndefined();
  expect(rows(shown)).toEqual(['Pokládka vinylu, Svoboda, Bubeneč, Probíhá', 'Podlaha 2026, Horáková, Nabídnuto', 'Obhlídka kuchyně, Poptávka']);
});

/** Přihrádka, kde první stránka došla a další spadla; `later` odpovídá na všechno po tom. */
async function afterFailedMore(later: (request: Recorded) => Reply | Promise<Reply>) {
  let failed = false;
  const shown = await open((request) => {
    if (failed) return later(request);
    if (!request.query.cursor) return { status: 200, body: request.query['filters[state]'] === 'open' ? page([vinyl, floor], 'cursor-2', 3) : page([]) };
    failed = true;

    return 'network';
  });
  await tap(buttonNamed(shown.screen, MORE));
  await settle();

  return shown;
}

it('obnovení výpisu po spadlé další stránce neukáže starou chybu nahoře jako novou; po obnovení věta zmizí', async () => {
  let release: (reply: Reply) => void = () => undefined;
  const shown = await afterFailedMore((request) => (request.query['filters[state]'] === 'open' ? new Promise<Reply>((resolve) => (release = resolve)) : { status: 200, body: page([]) }));

  await act(async () => void shown.client.invalidateQueries());
  await settle();

  expect(textsOf(shown.screen)).not.toContain(networkFailure.message);
  expect(textsOf(shown.screen).filter((text) => text === RETRY)).toHaveLength(1);
  expect(nativeSystem.announcements).toEqual([MORE_FAILED]);
  expect(rows(shown)).toEqual(['Pokládka vinylu, Svoboda, Bubeneč, Probíhá', 'Podlaha 2026, Horáková, Nabídnuto']);

  release({ status: 200, body: page([vinyl, floor], 'cursor-2', 3) });
  await settle();

  expect(textsOf(shown.screen)).not.toContain(MORE_FAILED);
  expect(buttonNamed(shown.screen, MORE)).toBeDefined();
});

it('přepnutí na „Hotové“ a zpět po spadlé další stránce nahoře žádnou chybu neukáže', async () => {
  const shown = await afterFailedMore((request) => (request.query['filters[state]'] === 'open' ? new Promise<Reply>(() => undefined) : { status: 200, body: page([]) }));

  await switchTo(shown, 'Hotové · 0');
  await switchTo(shown, 'Rozdělané · 3');

  expect(textsOf(shown.screen)).not.toContain(networkFailure.message);
  expect(textsOf(shown.screen).filter((text) => text === RETRY)).toHaveLength(1);
  expect(rows(shown)).toEqual(['Pokládka vinylu, Svoboda, Bubeneč, Probíhá', 'Podlaha 2026, Horáková, Nabídnuto']);
});

it('když po spadlé další stránce spadne i obnovení na chybě serveru, přihrádka to nahoře řekne', async () => {
  const shown = await afterFailedMore(() => ({ status: 500, body: { message: 'Server Error' } }));

  await act(async () => void shown.client.invalidateQueries());
  await settle();

  expect(textsOf(shown.screen)).not.toContain(MORE_FAILED);
  expect(textsOf(shown.screen).filter((text) => text === RETRY)).toHaveLength(1);
  expect(buttonNamed(shown.screen, MORE)).toBeDefined();
  expect(nativeSystem.announcements).toHaveLength(2);
});

it('bez signálu o spadlé další stránce mlčí, řekne to lišta: věta není a tlačítko je dál „Ukázat další“', async () => {
  const shown = await open((request) => (request.query.cursor ? 'network' : { status: 200, body: page([vinyl, floor], 'cursor-2', 3) }));

  await act(async () => onlineManager.setOnline(false));
  await tap(buttonNamed(shown.screen, MORE));
  await settle();

  expect(openCursors(shown)).toEqual([undefined, 'cursor-2']);
  expect(textsOf(shown.screen)).not.toContain(MORE_FAILED);
  expect(textsOf(shown.screen)).not.toContain(networkFailure.message);
  expect(textsOf(shown.screen)).not.toContain(RETRY);
  expect(buttonNamed(shown.screen, MORE)?.props.accessibilityState).toEqual({ disabled: false, busy: false });
  expect(nativeSystem.announcements).toEqual([]);
  expect(rows(shown)).toEqual(['Pokládka vinylu, Svoboda, Bubeneč, Probíhá', 'Podlaha 2026, Horáková, Nabídnuto']);
});

it('každý pohled stránkuje zvlášť: další stránka hotových nese filtr hotových', async () => {
  const shown = await open((request) => ({ status: 200, body: request.query.cursor ? page([job(8, 'Terasa', 'lost')]) : page([job(9, 'Koupelna', 'completed')], 'cursor-closed', 2) }));

  await switchTo(shown, 'Hotové · 2');
  await tap(buttonNamed(shown.screen, MORE));
  await settle();

  expect(asked(shown).at(-1)).toEqual(read({ 'filters[state]': 'closed', cursor: 'cursor-closed' }));
  expect(rows(shown)).toEqual(['Koupelna, Dokončeno', 'Terasa, Ztraceno']);
});

it('dokud první odpověď nepřišla, čtečka slyší, že se zakázky načítají, a prázdný stav se neukáže', async () => {
  const { screen } = await open(() => new Promise<Reply>(() => undefined));

  expect(byType(screen, 'ActivityIndicator').map((node) => node.props.accessibilityLabel)).toEqual(['Načítám zakázky']);
  expect(textsOf(screen)).toEqual(['Šuplík', 'Zakázky', 'Rozdělané', 'Hotové']);
});

it('když první čtení spadne, přihrádka to řekne bez prázdného stavu a „Zkusit znovu“ zakázky načte', async () => {
  let reply: Reply = 'network';
  const shown = await open(() => reply);

  expect(textsOf(shown.screen)).toContain(networkFailure.message);
  expect(rows(shown)).not.toContain(EMPTY_OPEN);

  reply = { status: 200, body: page([vinyl]) };
  await tap(buttonNamed(shown.screen, RETRY));
  await settle();

  expect(textsOf(shown.screen)).not.toContain(networkFailure.message);
  expect(rows(shown)).toEqual(['Pokládka vinylu, Svoboda, Bubeneč, Probíhá']);
});

/** Celý šuplík, kde server k Zakázkám poslal `count` rozdělaných a k Dokladům počet, který dlaždice Doklady zatím neumí říct. */
const whole = (count?: number) =>
  show(<WholeDrawerScreen companyId={COMPANY} />, () => ({
    status: 200,
    body: { today: '2026-11-09', recent_days: [], sections: [{ name: 'documents', count: 62 }, count === undefined ? { name: 'jobs' } : { name: 'jobs', count }] },
  }));

it.each([
  [0, 'žádná rozdělaná'],
  [1, '1 rozdělaná'],
  [3, '3 rozdělané'],
  [5, '5 rozdělaných'],
])('dlaždice Zakázky v celém šuplíku řekne počet rozdělaných ze serveru (%i) slovy „%s“, i čtečce', async (count, words) => {
  const { screen } = await whole(count);

  expect(textsOf(screen)).toContain(words);
  expect(buttonNamed(screen, `Zakázky, ${words}`)).toBeDefined();
});

it('bez počtu ze serveru má dlaždice Zakázky jen název; počet u přihrádky, která údaj nemá, se neukáže', async () => {
  const { screen } = await whole();

  expect(buttonNamed(screen, 'Zakázky')).toBeDefined();
  expect(buttonNamed(screen, 'Doklady')).toBeDefined();
});
