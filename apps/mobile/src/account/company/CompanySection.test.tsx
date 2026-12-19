import { QueryClientProvider } from '@tanstack/react-query';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { networkFailure } from '@/api/rejection';
import { createQueryClient } from '@/query/createQueryClient';
import { settle } from '@/testSupport/conversationScreen';
import { me, type Recorded } from '@/testSupport/fakeServer';
import { fakeServices } from '@/testSupport/fakeServices';
import { nativeSystem, resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, readableOf, renderNative, tap, textsOf, unmountAll, visibleToReaderOf } from '@/testSupport/renderNative';
import { provideServices } from '@/testSupport/servicesMock';
import { minimumTouchTarget } from '@/ui/theme';
import { registered, toldByHand } from './companyFixtures';
import { CompanySection } from './CompanySection';
import type { CompanyDetails } from './useCompanyDetails';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

/* Oddíl Firma v Účtu (#1560): údaje a účty ke čtení, „Změnit“ otevře rozhovor s Bárou. */

beforeEach(() => resetNativeSystem());
afterEach(unmountAll);

const COMPANY = me.companies[0]!.id;
const DETAILS_PATH = `/companies/${COMPANY}/details`;
const CHANGE = 'Změnit údaje firmy a účty přes Báru';

type Reply = { status: number; body?: unknown } | 'network';

async function open(reply: (request: Recorded) => Reply) {
  const { server, services } = fakeServices(reply);
  provideServices(services);
  await services.session.signedIn('t-1');
  const screen = await renderNative(
    <QueryClientProvider client={createQueryClient()}>
      <CompanySection companyId={COMPANY} />
    </QueryClientProvider>,
  );
  await settle();

  return { screen, server };
}

const serving = (details: CompanyDetails) => (request: Recorded): Reply => (request.path === '/me' ? { status: 200, body: me } : request.path === DETAILS_PATH ? { status: 200, body: details } : { status: 404 });
type Screen = Awaited<ReturnType<typeof open>>['screen'];
const labels = (screen: Screen) => readableOf(screen).map((node) => String(node.props.accessibilityLabel));
const headings = (screen: Screen) => visibleToReaderOf(screen).filter((node) => node.props.accessibilityRole === 'header').map((node) => node.children.join(''));

it('čte údaje firmy jedním dotazem a ukáže je s tím, odkud jsou', async () => {
  const { screen, server } = await open(serving(registered));

  expect(server.requests.filter(({ path }) => path === DETAILS_PATH).map(({ method }) => method)).toEqual(['GET']);
  expect(headings(screen)).toEqual(['Firma', 'Bankovní účty']);
  expect(labels(screen)).toEqual(
    expect.arrayContaining([
      'Hájek podlahy s.r.o., Jméno · z registru',
      '12345678, IČO · z registru',
      'CZ12345678, DIČ · z registru',
      'Plátce DPH, DPH · z registru',
      'Krátká 3, 602 00 Brno, Česko, Sídlo · z registru',
      'Zapsána u Krajského soudu v Brně, oddíl C, vložka 12345, Zápis · z registru',
    ]),
  );
});

it('údaje řečené ručně říkají „řekl jsi“, neplátce nemá DIČ a údaj o zápisu má vlastní zdroj', async () => {
  const { screen } = await open(serving({ ...toldByHand, registry_entry_source: 'register' }));

  expect(labels(screen)).toEqual(expect.arrayContaining(['Josef Novák, Jméno · řekl jsi', 'Neplátce DPH, DPH · řekl jsi', 'Zapsán u ÚMČ Praha 6, Zápis · z registru']));
  expect(textsOf(screen)).not.toContain('DIČ · řekl jsi');
});

it('zdroj, který aplikace nezná, ani nepotvrzené údaje žádný „odkud je“ nemají', async () => {
  const { screen } = await open(serving({ ...registered, source: 'brand_new' as never, registry_entry_source: null }));

  expect(labels(screen)).toEqual(expect.arrayContaining(['Hájek podlahy s.r.o., Jméno', '12345678, IČO', 'Zapsána u Krajského soudu v Brně, oddíl C, vložka 12345, Zápis']));
});

it('účty jsou v pořadí od serveru, výchozí je označený a čtečka ho řekne', async () => {
  const { screen } = await open(serving(registered));

  const accounts = labels(screen).filter((label) => label.includes('IBAN'));
  expect(accounts).toEqual(['19-2000145399/0800, IBAN CZ6508000000192000145399, výchozí', '123456789/2010, IBAN CZ6920100000000123456789']);
});

it('bez účtu je prázdný stav, který řekne, jak účet přidat, a „Změnit“ zůstává', async () => {
  const { screen } = await open(serving(toldByHand));

  expect(labels(screen)).toContain('Zatím nemáš žádný účet. Řekni Báře číslo účtu, na který ti mají zákazníci platit. Přidá ho, až to potvrdíš.');
  expect(buttonNamed(screen, CHANGE)).toBeDefined();
});

it('„Změnit“ otevře rozhovor s Bárou, druhé ťuknutí už nic neudělá a nic se nepošle na server', async () => {
  const { screen, server } = await open(serving(registered));
  const change = buttonNamed(screen, CHANGE);

  await tap(change);
  await tap(change);

  expect(nativeSystem.navigations).toEqual([{ method: 'dismissTo', href: '/' }]);
  expect(server.requests.every(({ method }) => method === 'GET')).toBe(true);
});

it('je jen ke čtení: jediné tlačítko je „Změnit“, žádné pole k psaní', async () => {
  const { screen } = await open(serving(registered));
  const buttons = visibleToReaderOf(screen).filter((node) => node.props.accessibilityRole === 'button');

  expect(buttons.map(({ props }) => props.accessibilityLabel)).toEqual([CHANGE]);
  expect(visibleToReaderOf(screen).filter((node) => node.type === 'TextInput')).toEqual([]);
  const style = Object.assign({}, ...[buttons[0]!.props.style].flat(Infinity).filter(Boolean)) as { minHeight?: number; height?: number };
  const slop = buttons[0]!.props.hitSlop as number | undefined;
  expect((style.minHeight ?? style.height ?? 0) + 2 * (slop ?? 0)).toBeGreaterThanOrEqual(minimumTouchTarget);
});

it('když se údaje nenačtou, řekne to a „Zkusit znovu“ je načte; „Změnit“ bez údajů není', async () => {
  let reply: Reply = 'network';
  const { screen } = await open((request) => (request.path === DETAILS_PATH ? reply : { status: 200, body: me }));

  expect(textsOf(screen)).toContain(networkFailure.message);
  expect(buttonNamed(screen, CHANGE)).toBeUndefined();

  reply = { status: 200, body: registered };
  await tap(buttonNamed(screen, 'Zkusit znovu'));
  await settle();

  expect(textsOf(screen)).not.toContain(networkFailure.message);
  expect(buttonNamed(screen, CHANGE)).toBeDefined();
});
