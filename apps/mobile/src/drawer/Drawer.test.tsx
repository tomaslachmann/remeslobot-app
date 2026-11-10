import { onlineManager, QueryClientProvider } from '@tanstack/react-query';
import { act, type ReactElement } from 'react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { networkFailure } from '@/api/rejection';
import { offlineMessage } from '@/connectivity/offlineTexts';
import { createQueryClient } from '@/query/createQueryClient';
import { COMPANY, open as openConversation, page, settle } from '@/testSupport/conversationScreen';
import type { Recorded } from '@/testSupport/fakeServer';
import { fakeServices } from '@/testSupport/fakeServices';
import { nativeSystem, resetNativeSystem, setPlatform, setScreenFocused } from '@/testSupport/nativeMock';
import { buttonNamed, byLabel, byType, readableOf, renderNative, tap, textsOf, unmountAll } from '@/testSupport/renderNative';
import { provideServices } from '@/testSupport/servicesMock';
import { DrawerEntryScreen } from './entry/DrawerEntryScreen';
import type { Drawer } from './source/drawerSource';
import { WholeDrawerScreen } from './whole/WholeDrawerScreen';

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

const DRAWER_PATH = `/companies/${COMPANY}/drawer`;
const RETRY = 'Zkusit znovu';
const OPEN_WHOLE = 'Otevřít celý šuplík';

/** Pořadí přihrádek, jak ho drží server (`DrawerServiceProvider`). */
const sections = ['people', 'jobs', 'documents', 'money', 'days', 'notebook', 'price_list', 'agreements', 'step_log'].map((name) => ({ name }));
const titles = ['Lidé', 'Zakázky', 'Doklady', 'Peníze', 'Dny', 'Zápisník', 'Ceník', 'Dohody', 'Co udělala Bára'];

/** Pondělí 9. 11. 2026 je dnešek firmy; neděle věci neměla, server ji neposlal. */
const drawer: Drawer = {
  today: '2026-11-09',
  recent_days: [
    { date: '2026-11-09', things: 11, line: 'Dnes · 11 věcí' },
    { date: '2026-11-07', things: 9, line: 'sobota · 9 věcí' },
    { date: '2026-11-06', things: 1, line: 'pátek · 1 věc' },
  ],
  sections,
};

type Reply = { status: number; body?: unknown } | 'network';

/** Otevře obrazovku šuplíku nad falešným serverem, který na šuplík odpovídá podle `reply`. */
async function show(screen: ReactElement, reply: (request: Recorded) => Reply | Promise<Reply>) {
  const { server, services } = fakeServices(reply);
  provideServices(services);
  const client = createQueryClient();
  const shown = await renderNative(<QueryClientProvider client={client}>{screen}</QueryClientProvider>);
  await settle();

  return { screen: shown, server, client };
}

const entry = (reply: Parameters<typeof show>[1]) => show(<DrawerEntryScreen companyId={COMPANY} />, reply);
const whole = (reply: Parameters<typeof show>[1]) => show(<WholeDrawerScreen companyId={COMPANY} />, reply);
const serving = (body: Drawer) => () => ({ status: 200, body });
type Shown = Awaited<ReturnType<typeof show>>['screen'];
const titled = (screen: Shown) => readableOf(screen).filter((node) => titles.includes(node.props.accessibilityLabel));
const tiles = (screen: Shown) => titled(screen).map((node) => node.props.accessibilityLabel);
const setOnline = async (online: boolean) => {
  await act(async () => onlineManager.setOnline(online));
  await settle();
};

it('ťuknutí na pilulku Šuplík v rozhovoru zavře klávesnici a otevře vstup do šuplíku firmy rozhovoru', async () => {
  const { screen } = await openConversation(() => ({ status: 200, body: page([]) }));

  await tap(buttonNamed(screen, 'Šuplík'));

  expect(nativeSystem.keyboardDismissals).toBe(1);
  expect(nativeSystem.navigations).toEqual([{ method: 'navigate', href: { pathname: '/(app)/companies/[company]/drawer', params: { company: COMPANY } } }]);
});

it('vstup ukáže poslední dny řádkem ze serveru; dnešek je dnešek firmy a čtečka čte datum slovy', async () => {
  const { screen, server } = await entry(serving(drawer));

  expect(server.requests.map(({ method, path }) => `${method} ${path}`)).toEqual([`GET ${DRAWER_PATH}`]);
  expect(textsOf(screen)).toEqual(['Šuplík', 'Poslední dny', 'PO', '9', 'Dnes · 11 věcí', 'SO', '7', 'sobota · 9 věcí', 'PÁ', '6', 'pátek · 1 věc', OPEN_WHOLE]);
  expect(readableOf(screen).map((node) => node.props.accessibilityLabel)).toEqual(['pondělí 9. listopadu, Dnes · 11 věcí', 'sobota 7. listopadu, sobota · 9 věcí', 'pátek 6. listopadu, pátek · 1 věc']);
});

it('vstup bez dnů řekne, že tu zatím žádný den není, a do celého šuplíku pustí', async () => {
  const { screen } = await entry(serving({ ...drawer, recent_days: [] }));

  expect(readableOf(screen).map((node) => node.props.accessibilityLabel)).toEqual(['Zatím tu žádný den není. Jakmile spolu něco vyřídíme, najdeš tu každý den na jednom řádku.']);
  expect(buttonNamed(screen, OPEN_WHOLE)).toBeDefined();
});

const WHOLE = { method: 'replace', href: { pathname: '/(app)/companies/[company]/drawer/all', params: { company: COMPANY } } };
const scrimOf = (screen: Shown) => byType(screen, 'Pressable')[0];

it('vstup je povrch listu v modální trase: vlastní Modal nekreslí a čtečku drží v listu', async () => {
  const { screen } = await entry(serving(drawer));

  expect(byType(screen, 'Modal')).toEqual([]);
  expect(byType(screen, 'Animated.View').some((node) => node.props.accessibilityViewIsModal === true)).toBe(true);
});

it('„Otevřít celý šuplík“ list nahradí celým šuplíkem jen jednou, ani zavření po něm už nic nepošle', async () => {
  const { screen } = await entry(serving(drawer));

  await tap(buttonNamed(screen, OPEN_WHOLE));
  await tap(buttonNamed(screen, OPEN_WHOLE));
  await tap(buttonNamed(screen, 'Zavřít'));

  expect(nativeSystem.navigations).toEqual([WHOLE]);
});

it('dvojí ťuknutí na „Zavřít“ a ťuknutí do ztmavení hned po něm zavře list jen jednou', async () => {
  const { screen } = await entry(serving(drawer));

  await tap(buttonNamed(screen, 'Zavřít'));
  await tap(buttonNamed(screen, 'Zavřít'));
  await tap(scrimOf(screen));
  await tap(buttonNamed(screen, OPEN_WHOLE));

  expect(nativeSystem.navigations).toEqual([{ method: 'back' }]);
});

it('po návratu na obrazovku jde odejít znovu', async () => {
  const { screen } = await whole(serving(drawer));

  await tap(buttonNamed(screen, 'Zpět k Báře'));
  await act(async () => setScreenFocused(false));
  await act(async () => setScreenFocused(true));
  await tap(buttonNamed(screen, 'Zpět k Báře'));

  expect(nativeSystem.navigations).toEqual([{ method: 'back' }, { method: 'back' }]);
});

it('řádek dne zatím nikam nevede: není tlačítko a nemá šipku', async () => {
  const { screen: sheet } = await entry(serving(drawer));
  const day = byLabel(sheet, 'pondělí 9. listopadu, Dnes · 11 věcí');

  expect([day?.type, day?.props.accessibilityRole, day?.props.onPress]).toEqual(['View', undefined, undefined]);
  expect(byType(sheet, 'Icon').map((icon) => icon.props.name)).not.toContain('chevron');
});

const SECTION = (name: string) => ({ method: 'navigate', href: { pathname: '/(app)/companies/[company]/drawer/sections/[section]', params: { company: COMPANY, section: name } } });

it.each(sections.map(({ name }, index) => [titles[index], name]))('dlaždice %s je tlačítko a otevře přihrádku %s', async (title, name) => {
  const { screen } = await whole(serving(drawer));

  expect(titled(screen).map((node) => node.props.accessibilityRole)).toEqual(titles.map(() => 'button'));

  await tap(buttonNamed(screen, title));

  expect(nativeSystem.navigations).toEqual([SECTION(name)]);
});

it('dvojí ťuknutí na dlaždici, jiná dlaždice ani „Zpět k Báře“ hned po něm už nic dalšího nepošlou', async () => {
  const { screen } = await whole(serving(drawer));

  await tap(buttonNamed(screen, 'Peníze'));
  await tap(buttonNamed(screen, 'Peníze'));
  await tap(buttonNamed(screen, 'Lidé'));
  await tap(buttonNamed(screen, 'Zpět k Báře'));

  expect(nativeSystem.navigations).toEqual([SECTION('money')]);
});

it('po návratu z přihrádky jde otevřít další', async () => {
  const { screen } = await whole(serving(drawer));

  await tap(buttonNamed(screen, 'Peníze'));
  await act(async () => setScreenFocused(false));
  await act(async () => setScreenFocused(true));
  await tap(buttonNamed(screen, 'Lidé'));

  expect(nativeSystem.navigations).toEqual([SECTION('money'), SECTION('people')]);
});

it('lišta hledání na vstupu i v celém šuplíku zatím nic nepřijme', async () => {
  const [{ screen: sheet }, { screen: page }] = [await entry(serving(drawer)), await whole(serving(drawer))];

  for (const screen of [sheet, page]) {
    const field = byType(screen, 'TextInput')[0];

    expect([field?.props.editable, field?.props.accessibilityState]).toEqual([false, { disabled: true }]);
  }
});

it('celý šuplík ukáže dlaždice v pořadí ze serveru, bez údaje, a „Zpět k Báře“ vrátí do rozhovoru jen jednou', async () => {
  const { screen } = await whole(serving(drawer));

  expect(tiles(screen)).toEqual(titles);
  expect(byType(screen, 'Icon').map((icon) => icon.props.name)).toEqual(expect.arrayContaining(['usersLine', 'notebookLine']));

  await tap(buttonNamed(screen, 'Zpět k Báře'));
  await tap(buttonNamed(screen, 'Zpět k Báře'));

  expect(nativeSystem.navigations).toEqual([{ method: 'back' }]);
});

it('dlaždice aplikace neřadí: jiné pořadí ze serveru ukáže tak, jak přišlo, a po změně dat je nepřeskládá', async () => {
  const reversed = sections.toReversed();
  let served: Drawer = { ...drawer, sections: reversed };
  const { screen, client } = await whole(() => ({ status: 200, body: served }));
  const before = tiles(screen);

  served = { ...served, recent_days: [{ date: '2026-11-09', things: 12, line: 'Dnes · 12 věcí' }] };
  await act(async () => client.invalidateQueries());
  await settle();

  expect(before).toEqual(titles.toReversed());
  expect(tiles(screen)).toEqual(before);
});

it('přihrádka, kterou aplikace nezná, nic neshodí a ostatní zůstanou v pořadí', async () => {
  const { screen } = await whole(serving({ ...drawer, sections: [{ name: 'people' }, { name: 'warehouse' }, { name: 'money' }] }));

  expect(tiles(screen)).toEqual(['Lidé', 'Peníze']);
});

it('když první čtení spadne, obrazovka to řekne a „Zkusit znovu“ šuplík načte', async () => {
  let reply: Reply = 'network';
  const { screen } = await entry(() => reply);

  expect(textsOf(screen)).toContain(networkFailure.message);

  reply = { status: 200, body: drawer };
  await tap(buttonNamed(screen, RETRY));
  await settle();

  expect(textsOf(screen)).not.toContain(networkFailure.message);
  expect(byLabel(screen, 'pondělí 9. listopadu, Dnes · 11 věcí')).toBeDefined();
});

it('na iOS to bez signálu řekne list sám: lišta je pod ztmavením; po připojení věta zmizí', async () => {
  const { screen } = await entry(serving(drawer));

  await setOnline(false);
  expect(textsOf(screen)).toContain(offlineMessage);

  await setOnline(true);
  expect(textsOf(screen)).not.toContain(offlineMessage);
});

it('na Androidu list bez signálu mlčí: lišta nad ním zůstává vidět a řekla by to podruhé', async () => {
  setPlatform('android');
  const { screen } = await entry(serving(drawer));

  await setOnline(false);

  expect(textsOf(screen)).not.toContain(offlineMessage);
  expect(byLabel(screen, 'pondělí 9. listopadu, Dnes · 11 věcí')).toBeDefined();
});

it('když o neúspěchu mluví chyba čtení, list bez signálu neříká totéž podruhé', async () => {
  onlineManager.setOnline(false);
  const { screen } = await entry(() => 'network');

  expect(textsOf(screen)).toContain(networkFailure.message);
  expect(textsOf(screen)).not.toContain(offlineMessage);
});

it('bez signálu zůstanou poslední data a síťová chyba nad nimi mlčí; po připojení se šuplík načte znovu sám', async () => {
  let reply: Reply = { status: 200, body: drawer };
  const { screen, server, client } = await whole(() => reply);

  reply = 'network';
  await setOnline(false);
  await act(async () => client.invalidateQueries());
  await settle();

  expect(textsOf(screen)).not.toContain(networkFailure.message);
  expect(buttonNamed(screen, RETRY)).toBeUndefined();
  expect(tiles(screen)).toEqual(titles);

  reply = { status: 200, body: { ...drawer, sections: sections.slice(0, 2) } };
  const asked = server.requests.length;
  await setOnline(true);

  expect(server.requests.length).toBeGreaterThan(asked);
  expect(tiles(screen)).toEqual(['Lidé', 'Zakázky']);
});
