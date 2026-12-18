import { QueryClientProvider } from '@tanstack/react-query';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { networkFailure } from '@/api/rejection';
import { amountOf } from '@/text/figures';
import { createQueryClient } from '@/query/createQueryClient';
import { COMPANY, settle } from '@/testSupport/conversationScreen';
import { me, type Recorded } from '@/testSupport/fakeServer';
import { fakeServices } from '@/testSupport/fakeServices';
import { nativeSystem, resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, byLabel, readableOf, renderNative, tap, textsOf, unmountAll } from '@/testSupport/renderNative';
import { provideServices } from '@/testSupport/servicesMock';
import { DrawerSectionScreen } from '../../section/DrawerSectionScreen';
import { WholeDrawerScreen } from '../../whole/WholeDrawerScreen';
import { money, MALY_INVOICE, noMoney, NOVAK_INVOICE, YEAR } from './moneyFixtures';
import type { DrawerMoney } from './MoneyContent';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

beforeEach(() => resetNativeSystem());
afterEach(unmountAll);

const kc = (hellers: number) => amountOf(hellers);
const MONEY_PATH = `/companies/${COMPANY}/drawer/money`;

type Reply = { status: number; body?: unknown } | 'network';
type Gender = 'female' | 'male' | null;

/** Přihrádka Peníze nad falešným serverem; s `reader` je přihlášený účet s tím rodem (`null` účet bez rodu). */
async function openMoney(reply: (request: Recorded) => Reply, reader?: Gender) {
  const { server, services } = fakeServices((request) => (request.path === '/me' ? { status: 200, body: { ...me, gender: reader ?? null } } : reply(request)));
  if (reader !== undefined) await services.session.signedIn('t-1');
  provideServices(services);
  const screen = await renderNative(
    <QueryClientProvider client={createQueryClient()}>
      <DrawerSectionScreen companyId={COMPANY} name="money" />
    </QueryClientProvider>,
  );
  await settle();

  return { screen, reads: () => server.requests.filter(({ path }) => path === MONEY_PATH).length };
}

const serving = (body: DrawerMoney) => () => ({ status: 200, body });
const labelsOf = (screen: Awaited<ReturnType<typeof openMoney>>['screen']) => readableOf(screen).map((node) => node.props.accessibilityLabel);
const NOVAK = `Novák · ${kc(237500)}, 7 dnů po splatnosti, 2 připomínky, poslední 14. 12., Po splatnosti`;

it('čte peníze firmy jednou a ukáže souhrn měsíce s částkami ze serveru', async () => {
  const { screen, reads } = await openMoney(serving(money));

  expect(reads()).toBe(1);
  expect(labelsOf(screen)).toContain(`Vyfakturováno v prosinci, ${kc(5853000)}, 4 faktury`);
  expect(textsOf(screen)).toEqual(expect.arrayContaining(['Zaplaceno', kc(4102500), 'Čeká', kc(1513000), 'Po splatnosti', kc(237500), 'Náklady', kc(1230000)]));
});

it('bez nákladů měsíce řádek Náklady v souhrnu není', async () => {
  const { screen } = await openMoney(serving({ ...money, month: { ...money.month, costs: { spent: 0, count: 0 } } }));

  expect(textsOf(screen)).not.toContain('Náklady');
});

it('Kdo dluží říká u každé faktury odběratele, zbývající částku, splatnost nebo dny po ní a odeslané připomínky; slovo stavu je odznak', async () => {
  const { screen } = await openMoney(serving(money));

  expect(labelsOf(screen)).toEqual(expect.arrayContaining([NOVAK, `Svoboda · ${kc(1513000)}, splatná 30. 12., Čeká`]));
  expect(textsOf(screen)).toContain('Kdo dluží');
});

it('částečně zaplacená faktura ukáže, z kolika je zbytek; odběratel bez jména je číslo faktury', async () => {
  const partly = { ...money.debtors[1], buyer: null, outstanding: 500000 };
  const { screen } = await openMoney(serving({ ...money, debtors: [partly] }));

  expect(labelsOf(screen)).toContain(`Faktura 2026000042 · ${kc(500000)}, splatná 30. 12., z ${kc(1513000)}, Čeká`);
});

it('ťuknutí na dlužnou fakturu otevře doklad jen s jeho ID a druhé ťuknutí druhý doklad neotevře', async () => {
  const { screen } = await openMoney(serving(money));

  await tap(buttonNamed(screen, NOVAK));
  await tap(buttonNamed(screen, `Svoboda · ${kc(1513000)}, splatná 30. 12., Čeká`));

  expect(nativeSystem.navigations).toEqual([
    { method: 'navigate', href: { pathname: '/(app)/companies/[company]/drawer/documents/[document]', params: { company: COMPANY, document: NOVAK_INVOICE, from: 'money' } } },
  ]);
});

it('Naposledy zaplaceno říká den, odkud o platbě Bára ví (řemeslník bez rodu: „řekl jsi“, banka: „z banky“) a částku s plusem', async () => {
  const { screen } = await openMoney(serving(money));

  expect(textsOf(screen)).toEqual(expect.arrayContaining(['Naposledy zaplaceno', 'Malý', '17. 12. · řekl jsi', `+ ${kc(480000)}`, 'Dvořák, Faktura 2026000031', '12. 12. · z banky', `+ ${kc(690000)}`]));
});

it.each([
  ['female', '17. 12. · řekla jsi'],
  ['male', '17. 12. · řekl jsi'],
] as const)('původ „řekl jsi“ je v rodě účtu čtenáře (%s)', async (gender, line) => {
  const { screen } = await openMoney(serving(money), gender);

  expect(textsOf(screen)).toContain(line);
});

it('platba jedné faktury otevře její doklad; platba rozdělená na víc faktur není tlačítko', async () => {
  const { screen } = await openMoney(serving(money));

  expect(buttonNamed(screen, `Dvořák, Faktura 2026000031, 12. 12. · z banky, + ${kc(690000)}`)).toBeUndefined();
  await tap(buttonNamed(screen, `Malý, 17. 12. · řekl jsi, + ${kc(480000)}`));

  expect(nativeSystem.navigations).toEqual([
    { method: 'navigate', href: { pathname: '/(app)/companies/[company]/drawer/documents/[document]', params: { company: COMPANY, document: MALY_INVOICE, from: 'money' } } },
  ]);
});

it('platba z jiného roku nese rok a původ, který aplikace nezná, slovo nemá', async () => {
  const old = { ...money.recent_payments[0], paid_on: `${YEAR - 1}-11-03`, source: 'terminal' };
  const { screen } = await openMoney(serving({ ...money, recent_payments: [old] }));

  expect(textsOf(screen)).toContain(`3. 11. ${YEAR - 1}`);
});

it('když nikdo nedluží, Bára to řekne větou; bez plateb oddíl Naposledy zaplaceno není', async () => {
  const { screen } = await openMoney(serving({ ...money, debtors: [], recent_payments: [] }));

  expect(textsOf(screen)).toContain('Nikdo ti nedluží.');
  expect(textsOf(screen)).not.toContain('Naposledy zaplaceno');
});

it('bez jediné faktury, platby a nákladu Bára řekne, jak se přihrádka naplní', async () => {
  const { screen } = await openMoney(serving(noMoney));

  expect(textsOf(screen)).toContain('Zatím tu není co počítat');
  expect(textsOf(screen)).not.toContain('Kdo dluží');
});

it('když čtení spadne, přihrádka to řekne místo oddílů a „Zkusit znovu“ načte peníze', async () => {
  let fail = true;
  const { screen, reads } = await openMoney(() => (fail ? 'network' : { status: 200, body: money }));

  expect(textsOf(screen)).toContain(networkFailure.message);
  expect(textsOf(screen)).not.toContain('Kdo dluží');
  fail = false;
  await tap(buttonNamed(screen, 'Zkusit znovu'));
  await settle();

  expect(reads()).toBe(2);
  expect(textsOf(screen)).toContain('Kdo dluží');
});

type Figures = { owed: number; overdue_count: number };

async function openTiles(tile: { count: number; figures?: Figures } | undefined) {
  const { services } = fakeServices(() => ({ status: 200, body: { today: `${YEAR}-12-18`, recent_days: [], sections: [{ name: 'money', ...tile }] } }));
  provideServices(services);

  return renderNative(
    <QueryClientProvider client={createQueryClient()}>
      <WholeDrawerScreen companyId={COMPANY} />
    </QueryClientProvider>,
  ).then(async (screen) => {
    await settle();

    return screen;
  });
}

const markers = (screen: Awaited<ReturnType<typeof openTiles>>) => screen.queryAll((node) => node.props.testID === 'attentionMarker').length;

it.each([
  [{ owed: 8974000, overdue_count: 2 }, `dluží ${kc(8974000)}`, 1],
  [{ owed: 237550, overdue_count: 1 }, `dluží ${kc(237550)}`, 1],
  // Neuhrazená faktura, která ještě není po splatnosti, dluh je, ale tečka nesvítí.
  [{ owed: 230000, overdue_count: 0 }, `dluží ${kc(230000)}`, 0],
  [{ owed: 0, overdue_count: 0 }, 'nikdo nedluží', 0],
])('dlaždice v celém šuplíku řekne dlužnou částku (%j) větou „%s“ a tečka svítí, jen když je faktura po splatnosti', async (figures, words, dots) => {
  const screen = await openTiles({ count: 3, figures });

  expect(byLabel(screen, `Peníze, ${words}`)).toBeDefined();
  expect(markers(screen)).toBe(dots);
});

it('dlaždice čtečce řekne celou větu s názvem a částkou, ne počet faktur', async () => {
  const screen = await openTiles({ count: 12, figures: { owed: 8974000, overdue_count: 4 } });

  expect(readableOf(screen).map((node) => node.props.accessibilityLabel)).toContain(`Peníze, dluží ${kc(8974000)}`);
  expect(textsOf(screen)).toContain(`dluží ${kc(8974000)}`);
  expect(textsOf(screen).join(' ')).not.toContain('neuhrazen');
});

it('dlaždice s počtem, ale bez částky ze serveru nemá údaj ani tečku', async () => {
  const screen = await openTiles({ count: 3 });

  expect(byLabel(screen, 'Peníze')).toBeDefined();
  expect(markers(screen)).toBe(0);
});

it('dlaždice bez počtu ze serveru nemá ani údaj, ani tečku', async () => {
  const screen = await openTiles(undefined);

  expect(byLabel(screen, 'Peníze')).toBeDefined();
  expect(markers(screen)).toBe(0);
});
