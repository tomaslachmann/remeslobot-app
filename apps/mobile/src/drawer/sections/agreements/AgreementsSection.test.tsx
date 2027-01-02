import { QueryClientProvider } from '@tanstack/react-query';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { networkFailure } from '@/api/rejection';
import { createQueryClient } from '@/query/createQueryClient';
import { COMPANY, settle } from '@/testSupport/conversationScreen';
import type { Recorded } from '@/testSupport/fakeServer';
import { fakeServices } from '@/testSupport/fakeServices';
import { nativeSystem, resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, byLabel, byType, labelledOf, readableOf, renderNative, tap, textsOf, touchableOf, unmountAll, visibleToReaderOf } from '@/testSupport/renderNative';
import { provideServices } from '@/testSupport/servicesMock';
import type { OpenProposal } from '@/conversation/proposals/proposalModule';
import { DrawerSectionScreen } from '../../section/DrawerSectionScreen';
import { WholeDrawerScreen } from '../../whole/WholeDrawerScreen';
import { emptyAgreements, fullAgreements, rule, waitingRule } from './agreementsFixtures';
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
/** Návrh z novějšího serveru bez věty: kontrakt ho nezná, proto přetypování. */
const unreadable = () => ({ ...waitingRule('p-new', 'x', '2026-11-01T10:00:00+01:00'), payload: { text: null, command: { type: 'brand_new_command', input: {} } } }) as unknown as OpenProposal;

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
    'Termíny, Jednej sama',
    'Zprávy vlastními slovy, Jednej sama',
    'Peníze, Zeptej se mě',
    '„Nabídky urguj po pěti dnech.“, z tvé věty · celá firma · 3. 9. · Budu se tím řídit, ale zatím to nedokážu zaručit.',
    '„Tchánovi nikdy nepřipomínej.“, z tvé věty · Josef Novák · 12. 10. · platí natvrdo',
    '„Zákazníkům piš jen ve všední dny 8–18.“, výchozí · celá firma · 1. 11. · platí natvrdo',
    '„Kolínko“ = přechodová lišta 120 Kč, z hovoru 4. 10.',
    'Zákazníkům píšeš krátce a vykáš, můj postřeh 20. 10.',
  ]) {
    expect(labels).toContain(label);
    expect(after(label)).toBe('Změnit');
  }
  // Čekající návrh se schvaluje nebo odmítá v rozhovoru, proto „Odpovědět“.
  expect(labels).toContain('Faktury Novákovi mám posílat e-mailem, ne SMS. Platí to?, čeká od 30. 10.');
  expect(after('Faktury Novákovi mám posílat e-mailem, ne SMS. Platí to?, čeká od 30. 10.')).toBe('Odpovědět');
  expect(changeButtons(screen)).toHaveLength(8);
  expect(buttonNamed(screen, 'Odpovědět')).toBeDefined();
});

it('„Změnit“ otevře rozhovor s Bárou, druhé ťuknutí už nic nepošle', async () => {
  const { screen, server } = await openAgreements(serving(fullAgreements));
  const [first, second] = changeButtons(screen);

  await tap(first);
  await tap(second);

  expect(nativeSystem.navigations).toEqual([{ method: 'dismissTo', href: '/' }]);
  expect(server.requests).toHaveLength(1);
});

it('v Dohodách není vypínač ani formulář: kromě „Změnit“ a „Odpovědět“ jsou tlačítka jen obrazovky (zpět, mluvit)', async () => {
  const { screen } = await openAgreements(serving(fullAgreements));
  const buttons = touchableOf(screen).filter((node) => node.props.accessibilityRole === 'button').map((node) => node.props.accessibilityLabel);

  expect(new Set(buttons.filter((label) => label !== 'Změnit' && label !== 'Odpovědět'))).toEqual(new Set(['Zpět do šuplíku', 'Mluvit']));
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
  const { screen } = await openAgreements(serving({ ...emptyAgreements, waiting: [unreadable()] }));

  expect(headingsOf(screen)).not.toContain('4 · Čeká na tvoje ano');
});

it('nerozumitelná karta ve „Čeká na tvoje ano“ se přeskočí, srozumitelná zůstane', async () => {
  const { screen } = await openAgreements(serving({ ...emptyAgreements, waiting: [unreadable(), waitingRule('p-ok', 'Platí to?', '2026-10-30T18:00:00+01:00')] }));

  expect(headingsOf(screen)).toContain('4 · Čeká na tvoje ano');
  expect(labelsOf(screen)).toContain('Platí to?, čeká od 30. 10.');
  expect(touchableOf(screen).filter((node) => node.props.accessibilityLabel === 'Odpovědět')).toHaveLength(1);
});

it('pravidlo z jiného roku nese rok; neznámý původ pravidla slovo nemá, ale pravidlo zůstane', async () => {
  const { screen } = await openAgreements(
    serving({
      ...emptyAgreements,
      rules: [rule('old', 'Piš stručně.', 'sentence', '2025-09-03T10:00:00+02:00'), rule('new', 'Vykej.', 'brand_new_origin' as DrawerAgreements['rules'][number]['origin'], '2026-09-03T10:00:00+02:00')],
    }),
  );

  expect(labelsOf(screen)).toEqual(expect.arrayContaining(['„Piš stručně.“, z tvé věty · celá firma · 3. 9. 2025 · Budu se tím řídit, ale zatím to nedokážu zaručit.', '„Vykej.“, celá firma · 3. 9. · Budu se tím řídit, ale zatím to nedokážu zaručit.']));
});

it('když server poslal samostatnost, kterou aplikace nezná, oddíl se neukáže a netvrdí „Na všechno se ptám“', async () => {
  const { screen } = await openAgreements(serving({ ...emptyAgreements, autonomy: [{ area: 'weather', level: 'act', allows: true }] }));

  expect(headingsOf(screen)).toEqual(['Dohody', '1 · Pravidla', '2 · Co se naučila', '3 · Pevné hranice']);
  expect(textsOf(screen)).not.toContain('Na všechno se ptám');
});

it('pevné hranice samé neznámé: oddíl se neukáže', async () => {
  const { screen } = await openAgreements(serving({ ...emptyAgreements, fixed_boundaries: [{ code: 'brand_new_boundary' }] }));

  expect(headingsOf(screen)).not.toContain('5 · Pevné hranice');
  expect(textsOf(screen)).not.toContain('Tyhle nejdou vypnout.');
});

// Znění schválil zakladatel 22. 12. 2026 (#1617): fakturu Bára podle potvrzené dohody vystaví, hranice to nesmí popírat.
it('hranice o penězích a o slevě, stornu a faktuře říkají pravdu i s dohodou o fakturách', async () => {
  const { screen } = await openAgreements(serving(fullAgreements));

  expect(labelsOf(screen)).toEqual(expect.arrayContaining(['Platbu, dobropis ani změnu ceníku nikdy nepotvrdí sama', 'Slevu ani storno neudělá sama, fakturu jen podle dohody, kterou jí potvrdíš']));
});

it('strop zahajovaných zpráv nula říká, že Bára sama nezačne', async () => {
  const { screen } = await openAgreements(serving({ ...emptyAgreements, fixed_boundaries: [{ code: 'initiated_daily_limit', per_day: 0 }] }));

  expect(labelsOf(screen)).toContain('Sama zákazníkům psát nezačne');
});

it('paměť je jen první stránka: s dalšími stránkami to pod seznamem řekne, bez nich ne', async () => {
  const more = await openAgreements(serving({ ...fullAgreements, learned: { ...fullAgreements.learned, next_cursor: 'dalsi' } }));
  expect(textsOf(more.screen)).toContain('Tohle je posledních 2. Na starší se zeptej Báry.');
  await unmountAll();

  const all = await openAgreements(serving(fullAgreements));
  expect(textsOf(all.screen).some((text) => text.startsWith('Tohle je posledních'))).toBe(false);
});

it('pevné hranice jen z kódů serveru, s hodinami a stropem ze serveru, bez „Změnit“ a se zámkem', async () => {
  const { screen } = await openAgreements(
    serving({ ...emptyAgreements, fixed_boundaries: [{ code: 'quiet_hours', from: '23:00', until: '05:30' }, { code: 'initiated_daily_limit', per_day: 5 }, { code: 'brand_new_boundary' }, { code: 'says_it_is_ai' }] }),
  );

  expect(labelsOf(screen)).toEqual(expect.arrayContaining(['Mezi 23:00 a 05:30 zákazníkům sama nezačne', 'Sama zahájí nejvýš 5 zpráv zákazníkovi denně', 'Vždy řekne, že je AI']));
  expect(textsOf(screen)).not.toContain('Platbu, dobropis ani změnu ceníku nikdy nepotvrdí sama');
  expect(textsOf(screen)).toContain('Tyhle nejdou vypnout.');
  expect(byType(screen, 'Icon').map((icon) => icon.props.name)).toContain('lock');
  expect(changeButtons(screen)).toEqual([]);
});

it('oblast nebo úroveň, kterou aplikace nezná, se přeskočí; úroveň, která dnes nic nepovolí, to řekne', async () => {
  const { screen } = await openAgreements(
    serving({
      ...emptyAgreements,
      autonomy: [
        { area: 'appointments', level: 'act', allows: false },
        { area: 'weather', level: 'act', allows: true },
        { area: 'messages', level: 'brand_new_level', allows: true },
      ],
    }),
  );

  expect(labelsOf(screen)).toContain('Termíny, zatím se stejně zeptá, Jednej sama');
  expect(changeButtons(screen)).toHaveLength(1);
  expect(textsOf(screen)).not.toContain('Na všechno se ptám');
});

it('oblasti bez dohody server pošle s úrovní ask: ukážou se jako „Zeptej se mě“ bez poznámky „zatím se stejně zeptá“', async () => {
  const { screen } = await openAgreements(
    serving({
      ...emptyAgreements,
      autonomy: [
        { area: 'appointments', level: 'act', allows: true },
        { area: 'money', level: 'ask', allows: false },
        { area: 'messages', level: 'ask', allows: false },
      ],
    }),
  );

  expect(labelsOf(screen)).toEqual(expect.arrayContaining(['Termíny, Jednej sama', 'Peníze, Zeptej se mě', 'Zprávy vlastními slovy, Zeptej se mě']));
  expect(labelsOf(screen).some((label) => label.includes('zatím se stejně zeptá'))).toBe(false);
  expect(textsOf(screen)).not.toContain('Na všechno se ptám');
});

it('když čtení spadne, přihrádka to řekne místo oddílů a jde to zkusit znovu', async () => {
  const { screen } = await openAgreements(() => 'network');

  expect(textsOf(screen)).toContain(networkFailure.message);
  expect(headingsOf(screen)).toEqual(['Dohody']);
  expect(buttonNamed(screen, 'Zkusit znovu')).toBeDefined();
});

it.each([
  [0, 'zatím žádná'],
  [1, '1 dohoda'],
  [2, '2 dohody'],
  [4, '4 dohody'],
  [5, '5 dohod'],
  [12, '12 dohod'],
])('dlaždice Dohody v celém šuplíku řekne počet platných dohod ze serveru (%i) slovy „%s“, i čtečce', async (count, words) => {
  const { services } = fakeServices(() => ({ status: 200, body: { today: '2026-11-09', recent_days: [], sections: [{ name: 'agreements', count }] } }));
  provideServices(services);
  const screen = await renderNative(
    <QueryClientProvider client={createQueryClient()}>
      <WholeDrawerScreen companyId={COMPANY} />
    </QueryClientProvider>,
  );
  await settle();

  expect(buttonNamed(screen, `Dohody, ${words}`)).toBeDefined();
});

/** Vypínač dohody (#2538): odškrtnutí se zeptá větou ze serveru a teprve „Zrušit dohodu“ ji ukončí. */
const NOTICE_ROW = '„Nabídky urguj po pěti dnech.“, z tvé věty · celá firma · 3. 9. · Budu se tím řídit, ale zatím to nedokážu zaručit.';
const QUESTION = 'Přestanu se řídit: „Nabídky urguj po pěti dnech.“ Platí pro: celá firma. Pak se zeptám.';
const ENDING = `/companies/${COMPANY}/drawer/agreements/version-1`;
const ending = (end: () => Reply) => (request: Recorded) =>
  request.method === 'POST' ? end() : request.path === `${ENDING}/ending` ? { status: 200, body: { question: QUESTION } } : { status: 200, body: fullAgreements };

it('platné dohody jsou zaškrtnuté; odškrtnutí se zeptá, „Nechat“ nic nepošle, „Zrušit dohodu“ ji ukončí a dohody se načtou znovu', async () => {
  const { screen, server } = await openAgreements(ending(() => ({ status: 204 })));
  const writes = () => server.requests.filter(({ method }) => method === 'POST').map(({ path }) => path);
  const reads = () => server.requests.filter(({ path }) => path === `/companies/${COMPANY}/drawer/agreements`).length;
  expect(readableOf(screen).filter((node) => node.props.accessibilityRole === 'checkbox').map((node) => node.props.accessibilityState.checked)).toEqual([true, true, true]);

  await tap(byLabel(screen, NOTICE_ROW));
  await settle();
  expect(textsOf(screen)).toContain(QUESTION);
  await tap(buttonNamed(screen, 'Nechat'));
  expect(textsOf(screen)).not.toContain(QUESTION);
  expect(writes()).toEqual([]);

  await tap(byLabel(screen, NOTICE_ROW));
  await settle();
  const before = reads();
  await tap(buttonNamed(screen, 'Zrušit dohodu'));
  await settle();

  expect(writes()).toEqual([`${ENDING}/end`]);
  expect(textsOf(screen)).not.toContain(QUESTION);
  expect(reads()).toBe(before + 1);
});

it('dohoda, která mezitím skončila: list řekne větu serveru a dohody se načtou znovu', async () => {
  const refused = 'Tahle dohoda už skončila.';
  const { screen, server } = await openAgreements(ending(() => ({ status: 422, body: { code: 'rule_already_ended', message: refused } })));
  await tap(byLabel(screen, NOTICE_ROW));
  await settle();
  await tap(buttonNamed(screen, 'Zrušit dohodu'));
  await settle();

  expect(textsOf(screen)).toContain(refused);
  expect(server.requests.filter(({ path }) => path === `/companies/${COMPANY}/drawer/agreements`)).toHaveLength(2);
});
