import { QueryClientProvider } from '@tanstack/react-query';
import { Linking } from 'react-native';
import type { TestInstance } from 'test-renderer';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { networkFailure } from '@/api/rejection';
import { createQueryClient } from '@/query/createQueryClient';
import { settle } from '@/testSupport/conversationScreen';
import { me, type Recorded } from '@/testSupport/fakeServer';
import { fakeServices } from '@/testSupport/fakeServices';
import { resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, renderNative, tap, textsOf, touchableOf, unmountAll } from '@/testSupport/renderNative';
import { provideServices } from '@/testSupport/servicesMock';
import { allGiven, forwardingOn, nothingGiven, withUnknownKind } from './accessFixtures';
import { AccessGrantsSection } from './AccessGrantsSection';
import type { AccessGrant } from './kinds/accessKind';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

/* Oddíl Přístupy v Účtu (#1636, UC-4): vypínače druhů přístupu, co Bára vidí a co bez něj nejde. */

beforeEach(() => resetNativeSystem());
afterEach(async () => {
  await unmountAll();
  vi.restoreAllMocks();
});

const COMPANY = me.companies[0]!.id;
const GRANTS = `/companies/${COMPANY}/access-grants`;
const WITHOUT_CALENDAR = 'Bez kalendáře nabídne termíny jen podle toho, co jí řekneš sám.';
const LATER = 'Zapnout půjde, až ti Bára přístup nabídne.';
const COMPANY_NOTE = 'Platí pro celou firmu, změna se projeví i ostatním.';

type Reply = { status: number; body?: unknown } | 'network';

/** Server s přístupy; `list` se čte při každém načtení, `write` odpovídá na zápis (zapnutí, vypnutí). */
async function open(list: () => AccessGrant[] | 'network', write: (request: Recorded) => Reply = () => ({ status: 200, body: { kind: 'calendar', state: 'revoked', snoozed_until: null } })) {
  const { server, services } = fakeServices((request: Recorded): Reply => {
    if (request.path === '/me') return { status: 200, body: me };
    if (request.method === 'GET' && request.path === GRANTS) {
      const grants = list();

      return grants === 'network' ? 'network' : { status: 200, body: { grants } };
    }
    if (request.path.startsWith(`${GRANTS}/`)) return write(request);

    return { status: 404 };
  });
  provideServices(services);
  await services.session.signedIn('t-1');
  const screen = await renderNative(
    <QueryClientProvider client={createQueryClient()}>
      <AccessGrantsSection companyId={COMPANY} />
    </QueryClientProvider>,
  );
  await settle();

  return { screen, server };
}

const switches = (screen: TestInstance) => touchableOf(screen).filter((node) => node.props.accessibilityRole === 'switch');
const switchNamed = (screen: TestInstance, label: string) => switches(screen).find((node) => node.props.accessibilityLabel === label);
const writes = (server: Awaited<ReturnType<typeof open>>['server']) => server.requests.filter(({ method }) => method !== 'GET');
const reads = (server: Awaited<ReturnType<typeof open>>['server']) => server.requests.filter(({ method, path }) => method === 'GET' && path === GRANTS);
const flip = async (screen: TestInstance, label: string) => {
  await tap(switchNamed(screen, label));
  await settle();
};

it('ukáže druhy v pořadí ze serveru s vypínači podle stavu; neznámý druh řádek nemá', async () => {
  const { screen } = await open(() => withUnknownKind);

  expect(switches(screen).map((node) => [node.props.accessibilityLabel, node.props.accessibilityState.checked])).toEqual([
    ['Oznámení', true],
    ['Kalendář', true],
    ['Kontakty', true],
    ['Přesměrování hovorů', false],
  ]);
});

it('u každého druhu řekne, co Bára vidí a co ne; „bez něj nejde“ jen u vypnutého; firemní přístup to říká', async () => {
  const { screen } = await open(() => allGiven);

  expect(textsOf(screen)).toEqual(
    expect.arrayContaining(['Bára uvidí, kdy máš v kalendáři obsazeno, aby uměla nabídnout volné termíny.', 'Názvy a popisy událostí neuvidí.', 'Hovory, které bereš sám, neuslyší.', COMPANY_NOTE]),
  );
  expect(textsOf(screen)).not.toContain(WITHOUT_CALENDAR);
  expect(textsOf(screen)).toContain('Bez přesměrování ti hovory zvoní jen na tvém telefonu.');
  expect(textsOf(screen).filter((text) => text === COMPANY_NOTE)).toHaveLength(1);
});

it('vypnutí zapíše odebrání, přístupy se načtou znovu a řádek řekne, co bez něj nejde', async () => {
  let revoked = false;
  const { screen, server } = await open(
    () => (revoked ? nothingGiven : allGiven),
    () => {
      revoked = true;

      return { status: 200, body: { kind: 'calendar', state: 'revoked', snoozed_until: null } };
    },
  );

  await flip(screen, 'Kalendář');

  const [write] = writes(server);
  expect([write?.method, write?.path]).toEqual(['DELETE', `${GRANTS}/calendar`]);
  expect(write?.headers.get('Idempotency-Key')).toMatch(/^uuid-/);
  expect(reads(server)).toHaveLength(2);
  expect(switchNamed(screen, 'Kalendář')?.props.accessibilityState.checked).toBe(false);
  expect(textsOf(screen)).toContain(WITHOUT_CALENDAR);
});

it('zapnutí přesměrování hovorů, které telefon nepotřebuje, zapíše udělení', async () => {
  let given = false;
  const { screen, server } = await open(
    () => (given ? forwardingOn : [...allGiven.slice(0, 1), ...allGiven.slice(3)]),
    () => {
      given = true;

      return { status: 200, body: { kind: 'call_forwarding', state: 'granted', snoozed_until: null } };
    },
  );

  await flip(screen, 'Přesměrování hovorů');

  const [write] = writes(server);
  expect([write?.method, write?.path]).toEqual(['PUT', `${GRANTS}/call_forwarding/grant`]);
  expect(switchNamed(screen, 'Přesměrování hovorů')?.props.accessibilityState.checked).toBe(true);
});

it('druh, který z Účtu zapnout nejde, má vypínač neaktivní a řekne proč; nic se nezapíše', async () => {
  const { screen, server } = await open(() => nothingGiven);

  expect(switchNamed(screen, 'Kalendář')?.props.accessibilityState.disabled).toBe(true);
  expect(textsOf(screen).filter((text) => text === LATER)).toHaveLength(2);

  await flip(screen, 'Kalendář');

  expect(writes(server)).toEqual([]);
});

it('oznámení jen otevřou nastavení telefonu, na serveru se nic nezapíše', async () => {
  const openSettings = vi.spyOn(Linking, 'openSettings').mockResolvedValue(undefined);
  const { screen, server } = await open(() => allGiven);

  await flip(screen, 'Oznámení');

  expect(openSettings).toHaveBeenCalledOnce();
  expect(writes(server)).toEqual([]);
  expect(switchNamed(screen, 'Oznámení')?.props.accessibilityState.checked).toBe(true);
});

it('když nastavení telefonu nejde otevřít, ťuknutí nic neudělá a nespadne', async () => {
  vi.spyOn(Linking, 'openSettings').mockRejectedValue(new Error('nejde'));
  const { screen } = await open(() => allGiven);

  await flip(screen, 'Oznámení');

  expect(switchNamed(screen, 'Oznámení')).toBeDefined();
});

it('server vypnutí odmítne: řekne důvod a vypínač zůstává zapnutý; výpadek sítě řekne větu o spojení', async () => {
  let reply: Reply = { status: 422, body: { code: 'unknown_access_kind', message: 'Tenhle přístup neznám.' } };
  const { screen } = await open(() => allGiven, () => reply);

  await flip(screen, 'Kalendář');
  expect(textsOf(screen)).toContain('Tenhle přístup neznám.');
  expect(switchNamed(screen, 'Kalendář')?.props.accessibilityState.checked).toBe(true);

  reply = 'network';
  await flip(screen, 'Kalendář');
  expect(textsOf(screen)).toContain(networkFailure.message);
  expect(switchNamed(screen, 'Kalendář')?.props.accessibilityState.checked).toBe(true);
});

it('když se přístupy nenačtou, řekne to a „Zkusit znovu“ je načte', async () => {
  let failing = true;
  const { screen } = await open(() => (failing ? 'network' : allGiven));

  expect(textsOf(screen)).toContain(networkFailure.message);
  expect(switches(screen)).toEqual([]);

  failing = false;
  await tap(buttonNamed(screen, 'Zkusit znovu'));
  await settle();

  expect(textsOf(screen)).not.toContain(networkFailure.message);
  expect(switches(screen)).toHaveLength(4);
});
