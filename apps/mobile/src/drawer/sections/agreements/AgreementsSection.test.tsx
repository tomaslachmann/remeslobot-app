import { QueryClientProvider } from '@tanstack/react-query';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { networkFailure } from '@/api/rejection';
import { createQueryClient } from '@/query/createQueryClient';
import { COMPANY, settle } from '@/testSupport/conversationScreen';
import type { Recorded } from '@/testSupport/fakeServer';
import { fakeServices } from '@/testSupport/fakeServices';
import { nativeSystem, resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, byType, labelledOf, readableOf, renderNative, tap, textsOf, touchableOf, unmountAll, visibleToReaderOf } from '@/testSupport/renderNative';
import { provideServices } from '@/testSupport/servicesMock';
import type { OpenProposal } from '@/conversation/proposals/proposalModule';
import { DrawerSectionScreen } from '../../section/DrawerSectionScreen';
import { emptyAgreements, fullAgreements, waitingRule } from './agreementsFixtures';
import type { DrawerAgreements } from './agreementsParts';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

/* Přihrádka Dohody (#295, návrh 33): co smí Bára sama, čím se řídí, co se naučila, co čeká a pevné hranice. */

beforeEach(() => {
  resetNativeSystem();
  vi.useFakeTimers({ toFake: ['Date'] });
  vi.setSystemTime(new Date(2026, 10, 9, 8, 0));
});
afterEach(async () => {
  await unmountAll();
  vi.useRealTimers();
});

type Reply = { status: number; body?: unknown } | 'network';

async function openAgreements(reply: (request: Recorded) => Reply) {
  const { server, services } = fakeServices(reply);
  provideServices(services);
  const screen = await renderNative(
    <QueryClientProvider client={createQueryClient()}>
      <DrawerSectionScreen companyId={COMPANY} name="agreements" />
    </QueryClientProvider>,
  );
  await settle();

  return { screen, server };
}

const serving = (body: DrawerAgreements) => () => ({ status: 200, body });
type Screen = Awaited<ReturnType<typeof openAgreements>>['screen'];

/** Nadpisy oddílů, jak je ohlásí čtečka. */
const headingsOf = (screen: Screen) => visibleToReaderOf(screen).filter((node) => node.props.accessibilityRole === 'header').map((node) => node.children.join(''));
const labelsOf = (screen: Screen) => readableOf(screen).map((node) => String(node.props.accessibilityLabel));
const changeButtons = (screen: Screen) => touchableOf(screen).filter((node) => node.props.accessibilityRole === 'button' && node.props.accessibilityLabel === 'Změnit');

it('čte dohody jedním dotazem a ukáže pět oddílů v pořadí z návrhu', async () => {
  const { screen, server } = await openAgreements(serving(fullAgreements));

  expect(server.requests.map(({ method, path }) => ({ method, path }))).toEqual([{ method: 'GET', path: `/companies/${COMPANY}/drawer/agreements` }]);
  expect(textsOf(screen)).toContain('Na čem jsme se domluvili. Měníš to větou Báře.');
  expect(headingsOf(screen)).toEqual(['Dohody', '1 · Co smí Bára sama', '2 · Pravidla', '3 · Co se naučila', '4 · Čeká na tvoje ano', '5 · Pevné hranice']);
});

it('každá položka čtečce řekne, co je, a hned za ní je „Změnit“', async () => {
  const { screen } = await openAgreements(serving(fullAgreements));
  const labels = labelledOf(screen).map((node) => String(node.props.accessibilityLabel));
  const after = (label: string) => labels[labels.indexOf(label) + 1];

  for (const label of [
    'Termíny, udělá a řekne',
    'Zprávy, sama',
    'Peníze, vždy se zeptá',
    '„Nabídky urguj po pěti dnech.“, z tvé věty · celá firma · 3. 9. · řídím se tím',
    '„Tchánovi nikdy nepřipomínej.“, z tvé věty · Josef Novák · 12. 10. · platí natvrdo',
    '„Zákazníkům piš jen ve všední dny 8–18.“, výchozí · celá firma · 1. 11. · platí natvrdo',
    '„Kolínko“ = přechodová lišta 120 Kč, z hovoru 4. 10.',
    'Zákazníkům píšeš krátce a vykáš, můj postřeh 20. 10.',
    'Faktury Novákovi mám posílat e-mailem, ne SMS. Platí to?, čeká od 30. 10.',
  ]) {
    expect(labels).toContain(label);
    expect(after(label)).toBe('Změnit');
  }
  expect(changeButtons(screen)).toHaveLength(9);
});

it('„Změnit“ otevře rozhovor s Bárou, druhé ťuknutí už nic nepošle', async () => {
  const { screen, server } = await openAgreements(serving(fullAgreements));
  const [first, second] = changeButtons(screen);

  await tap(first);
  await tap(second);

  expect(nativeSystem.navigations).toEqual([{ method: 'dismissTo', href: '/' }]);
  expect(server.requests).toHaveLength(1);
});

it('v Dohodách není vypínač ani formulář: kromě „Změnit“ jsou tlačítka jen obrazovky (zpět, mluvit)', async () => {
  const { screen } = await openAgreements(serving(fullAgreements));
  const buttons = touchableOf(screen).filter((node) => node.props.accessibilityRole === 'button').map((node) => node.props.accessibilityLabel);

  expect(new Set(buttons.filter((label) => label !== 'Změnit'))).toEqual(new Set(['Zpět do šuplíku', 'Mluvit']));
  expect(byType(screen, 'Switch')).toEqual([]);
  // Jediné pole je lišta, kterou se mluví s Bárou; přihrádka žádné nepřidá.
  expect(byType(screen, 'TextInput').length).toBeLessThanOrEqual(1);
});

it('nová firma: prázdné stavy oddílů, „Čeká na tvoje ano“ chybí a pevné hranice jsou', async () => {
  const { screen } = await openAgreements(serving(emptyAgreements));

  expect(headingsOf(screen)).toEqual(['Dohody', '1 · Co smí Bára sama', '2 · Pravidla', '3 · Co se naučila', '4 · Pevné hranice']);
  expect(labelsOf(screen)).toEqual(
    expect.arrayContaining([
      'Na všechno se ptám. Až mi řekneš, co smím dělat sama, uvidíš to tady.',
      'Zatím jsme se na ničem nedohodli. Řekni mi, jak to chceš dělat, třeba komu nemám psát. Zopakuju ti to, a až kývneš, budu se toho držet.',
      'Zatím jsem se nic nenaučila. Co mi řekneš nebo co uvidím opakovaně, si zapíšu sem.',
    ]),
  );
  expect(changeButtons(screen)).toEqual([]);
});

it('oddíl „Čeká na tvoje ano“ je jen, když něco čeká; návrh, který aplikace neumí ukázat, se nepočítá', async () => {
  // Druh příkazu z novějšího serveru bez věty: kontrakt ho nezná, proto přetypování.
  const unknown = { ...waitingRule('p-new', 'x', '2026-11-01T10:00:00+01:00'), payload: { text: null, command: { type: 'brand_new_command', input: {} } } } as unknown as OpenProposal;
  const { screen } = await openAgreements(serving({ ...emptyAgreements, waiting: [unknown] }));

  expect(headingsOf(screen)).not.toContain('4 · Čeká na tvoje ano');
});

it('pevné hranice jen z kódů serveru, s hodinami a stropem ze serveru, bez „Změnit“ a se zámkem', async () => {
  const { screen } = await openAgreements(
    serving({ ...emptyAgreements, fixed_boundaries: [{ code: 'quiet_hours', from: '23:00', until: '05:30' }, { code: 'initiated_daily_limit', per_day: 5 }, { code: 'brand_new_boundary' }, { code: 'says_it_is_ai' }] }),
  );

  expect(labelsOf(screen)).toEqual(expect.arrayContaining(['Mezi 23:00 a 05:30 zákazníkům sama nezačne', 'Sama zahájí nejvýš 5 zpráv zákazníkovi denně', 'Vždy řekne, že je AI']));
  expect(textsOf(screen)).not.toContain('Peníze nikdy nepotvrdí sama');
  expect(textsOf(screen)).toContain('Tyhle nejdou vypnout.');
  expect(byType(screen, 'Icon').map((icon) => icon.props.name)).toContain('lock');
  expect(changeButtons(screen)).toEqual([]);
});

it('oblast nebo úroveň, kterou aplikace nezná, se přeskočí; úroveň, která dnes nic nepovolí, to řekne', async () => {
  const { screen } = await openAgreements(
    serving({
      ...emptyAgreements,
      autonomy: [
        { area: 'appointments', level: 'do_and_tell', allows: false },
        { area: 'weather', level: 'alone', allows: true },
        { area: 'messages', level: 'brand_new_level', allows: true },
      ],
    }),
  );

  expect(labelsOf(screen)).toContain('Termíny, zatím se stejně zeptá, udělá a řekne');
  expect(changeButtons(screen)).toHaveLength(1);
  expect(textsOf(screen)).not.toContain('Na všechno se ptám');
});

it('když čtení spadne, přihrádka to řekne místo oddílů a jde to zkusit znovu', async () => {
  const { screen } = await openAgreements(() => 'network');

  expect(textsOf(screen)).toContain(networkFailure.message);
  expect(headingsOf(screen)).toEqual(['Dohody']);
  expect(buttonNamed(screen, 'Zkusit znovu')).toBeDefined();
});
