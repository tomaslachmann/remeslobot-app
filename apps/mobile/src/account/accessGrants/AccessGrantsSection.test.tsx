import { Linking } from 'react-native';
import { installNativeProbe } from '@/access/nativeAccess';
import { QueryClientProvider } from '@tanstack/react-query';
import type { TestInstance } from 'test-renderer';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { networkFailure } from '@/api/rejection';
import { proposalsKey } from '@/conversation/proposals/proposalSource';
import { createQueryClient } from '@/query/createQueryClient';
import { settle } from '@/testSupport/conversationScreen';
import { me, type Recorded } from '@/testSupport/fakeServer';
import { fakeServices } from '@/testSupport/fakeServices';
import { resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, renderNative, tap, textsOf, touchableOf, unmountAll } from '@/testSupport/renderNative';
import { provideServices } from '@/testSupport/servicesMock';
import { allGiven, nothingGiven, withUnknownKind } from './accessFixtures';
import { AccessGrantsSection } from './AccessGrantsSection';
import type { AccessGrant } from './kinds/accessKind';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

/* Oddíl Přístupy v Účtu (#1636, UC-4): vypínače kalendáře a kontaktů, potvrzení před vypnutím, co bez něj nejde. */

const phone = vi.hoisted(() => ({
  calendar: vi.fn(async () => ({ granted: true })),
  contacts: vi.fn(async () => ({ granted: true })),
  notifications: vi.fn(async () => ({ granted: true })),
  /** Co telefon odpoví na stav oznámení bez dotazu. */
  permission: { granted: true, status: 'granted', canAskAgain: true },
  permissionReads: 0,
  pushToken: vi.fn(async () => ({ type: 'ios', data: 'apns-1' })),
}));
vi.mock('expo-calendar', () => ({ requestCalendarPermissions: phone.calendar }));
vi.mock('expo-contacts', () => ({ requestPermissionsAsync: phone.contacts }));
vi.mock('expo-notifications', () => ({ AndroidImportance: { HIGH: 6 }, setNotificationChannelAsync: async () => null, requestPermissionsAsync: phone.notifications, getPermissionsAsync: async () => {
  phone.permissionReads++;

  return phone.permission;
}, getDevicePushTokenAsync: phone.pushToken }));

beforeEach(() => {
  resetNativeSystem();
  phone.calendar.mockReset();
  phone.contacts.mockReset();
  phone.notifications.mockReset().mockResolvedValue({ granted: true });
  phone.pushToken.mockClear();
  phone.permissionReads = 0;
  phone.permission = { granted: true, status: 'granted', canAskAgain: true };
  installNativeProbe(() => true);
});
afterEach(async () => {
  installNativeProbe(() => false);
  await unmountAll();
  vi.restoreAllMocks();
});

const COMPANY = me.companies[0]!.id;
const GRANTS = `/companies/${COMPANY}/access-grants`;
const IMPOSSIBLE = 'V téhle verzi aplikace přístup zapnout nejde.';
const CONTACTS_FORGETS = 'Bára smaže otisky čísel z kontaktů. Co jsi jí o soukromých číslech řekl sám, zůstane. Soukromé číslo, které jsi neoznačil, pak může založit rozhovor jako od zákazníka.';
const CALENDAR_FORGETS = 'Bára smaže obsazené časy načtené z kalendáře. To, co jsi jí o svém čase řekl sám, zůstane.';
const IN_PHONE_SETTINGS = 'Povolení jde vypnout i v nastavení telefonu.';
const CALENDAR_WITHOUT = 'Obsazené časy z kalendáře jsou smazané. Termíny nabídne jen podle toho, co jí řekneš sám.';

type Reply = { status: number; body?: unknown } | 'network';
type Opened = Awaited<ReturnType<typeof open>>;

/** Server s přístupy; `list` se čte při každém načtení, `write` odpovídá na zápis (vypnutí). */
async function open(
  list: () => AccessGrant[] | 'network',
  write: (request: Recorded) => Reply = () => ({ status: 200, body: { kind: 'calendar', state: 'revoked', snoozed_until: null } }),
  client = createQueryClient(),
) {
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
    <QueryClientProvider client={client}>
      <AccessGrantsSection companyId={COMPANY} />
    </QueryClientProvider>,
  );
  await settle();

  return { screen, server, client };
}

const switches = (screen: TestInstance) => touchableOf(screen).filter((node) => node.props.accessibilityRole === 'switch');
const switchNamed = (screen: TestInstance, label: string) => switches(screen).find((node) => node.props.accessibilityLabel === label);
const writes = (server: Opened['server']) => server.requests.filter(({ method }) => method !== 'GET');
const reads = (server: Opened['server']) => server.requests.filter(({ method, path }) => method === 'GET' && path === GRANTS);
const press = async (target: TestInstance | undefined) => {
  await tap(target);
  await settle();
};
const confirm = async (screen: TestInstance, label: string) => {
  await press(switchNamed(screen, label));
  await press(buttonNamed(screen, 'Vypnout'));
};

it('ukáže oznámení, kalendář a kontakty s vypínači podle stavu; přesměrování i neznámý druh řádek nemají', async () => {
  const { screen } = await open(() => withUnknownKind);

  expect(switches(screen).map((node) => [node.props.accessibilityLabel, node.props.accessibilityState.checked])).toEqual([
    ['Oznámení', true],
    ['Kalendář', true],
    ['Kontakty', true],
  ]);
});

it('u každého druhu řekne, co Bára vidí a co ne; „bez něj nejde“ jen u vypnutého, spolu s důvodem neaktivního vypínače', async () => {
  installNativeProbe((name) => name === 'CalendarNext');
  const { screen } = await open(() => [...allGiven.slice(0, 2), { ...allGiven[2]!, state: 'revoked' }]);

  expect(textsOf(screen)).toEqual(expect.arrayContaining(['Bára uvidí, kdy máš v kalendáři obsazeno, aby uměla nabídnout volné termíny.', 'Názvy a popisy událostí neuvidí.']));
  expect(textsOf(screen)).not.toContain(CALENDAR_WITHOUT);
  expect(textsOf(screen)).toContain('Otisky čísel z kontaktů jsou smazané. Čísla, která jsi jí sám označil jako soukromá, zná dál.');
  expect(textsOf(screen).filter((text) => text === IMPOSSIBLE)).toHaveLength(1);
  expect(switchNamed(screen, 'Kontakty')).toBeUndefined();
  expect(switchNamed(screen, 'Kalendář')?.props.accessibilityHint).toContain('Názvy a popisy událostí neuvidí.');
});

it('vypnutí napřed otevře potvrzení s tím, co se smaže; zrušení ani zavření nic nepošle', async () => {
  const { screen, server } = await open(() => allGiven);

  await press(switchNamed(screen, 'Kontakty'));
  expect(textsOf(screen)).toEqual(expect.arrayContaining(['Vypnout přístup: Kontakty?', CONTACTS_FORGETS]));
  expect(textsOf(screen)).not.toContain(IMPOSSIBLE);
  expect(writes(server)).toEqual([]);

  await press(buttonNamed(screen, 'Zrušit'));
  expect(textsOf(screen)).not.toContain(CONTACTS_FORGETS);

  await press(switchNamed(screen, 'Kalendář'));
  expect(textsOf(screen)).toContain(CALENDAR_FORGETS);
  await press(buttonNamed(screen, 'Zrušit'));
  expect(writes(server)).toEqual([]);
});

it('potvrzení zapíše odebrání, přístupy se načtou znovu a řádek řekne, co bez něj nejde', async () => {
  let revoked = false;
  const { screen, server } = await open(
    () => (revoked ? [{ ...allGiven[1]!, state: 'revoked' }] : allGiven),
    () => {
      revoked = true;

      return { status: 200, body: { kind: 'calendar', state: 'revoked', snoozed_until: null } };
    },
  );

  await confirm(screen, 'Kalendář');

  const [write] = writes(server);
  expect([write?.method, write?.path]).toEqual(['DELETE', `${GRANTS}/calendar`]);
  expect(write?.headers.get('Idempotency-Key')).toMatch(/^uuid-/);
  expect(reads(server)).toHaveLength(2);
  expect(switchNamed(screen, 'Kalendář')?.props.accessibilityState.checked).toBe(false);
  expect(textsOf(screen)).toContain(CALENDAR_WITHOUT);
  expect(switchNamed(screen, 'Kalendář')?.props.accessibilityHint).toContain(IN_PHONE_SETTINGS);
  expect(textsOf(screen).filter((text) => text === IN_PHONE_SETTINGS)).toHaveLength(1);
});

it.each(['none', 'offered', 'declined', 'granted'] as const)('ve stavu %s o povolení v nastavení telefonu nemluví: nic nebylo vypnuto', async (state) => {
  const { screen } = await open(() => [{ ...allGiven[1]!, state }]);

  expect(textsOf(screen)).not.toContain(IN_PHONE_SETTINGS);
  expect(switchNamed(screen, 'Kalendář')?.props.accessibilityHint).not.toContain(IN_PHONE_SETTINGS);
});

it('starý build bez modulů nenabídne zapnutí, vypnutí zůstane dostupné', async () => {
  installNativeProbe(() => false);
  const { screen, server } = await open(() => nothingGiven);
  expect(switches(screen)).toEqual([]);
  expect(textsOf(screen)).toEqual(expect.arrayContaining(['Kalendář', 'Kontakty', IMPOSSIBLE]));
  expect(writes(server)).toEqual([]);
  expect(phone.calendar).not.toHaveBeenCalled();
  expect(phone.contacts).not.toHaveBeenCalled();

  const active = await open(() => allGiven);
  await press(switchNamed(active.screen, 'Kalendář'));
  expect(textsOf(active.screen)).toContain(IMPOSSIBLE);
  await press(buttonNamed(active.screen, 'Vypnout'));
  expect(writes(active.server)[0]?.method).toBe('DELETE');
});

it('server vypnutí odmítne: řekne důvod a vypínač zůstává zapnutý; výpadek sítě řekne větu o spojení', async () => {
  let reply: Reply = { status: 422, body: { code: 'unknown_access_kind', message: 'Tenhle přístup neznám.' } };
  const { screen } = await open(() => allGiven, () => reply);

  await confirm(screen, 'Kalendář');
  expect(textsOf(screen)).toContain('Tenhle přístup neznám.');
  expect(switchNamed(screen, 'Kalendář')?.props.accessibilityState.checked).toBe(true);

  reply = 'network';
  await confirm(screen, 'Kalendář');
  expect(textsOf(screen)).toContain(networkFailure.message);
  expect(switchNamed(screen, 'Kalendář')?.props.accessibilityState.checked).toBe(true);
});

it('opakování po výpadku sítě nese stejný klíč, jiný druh nový', async () => {
  let reply: Reply = 'network';
  const { screen, server } = await open(() => allGiven, () => reply);

  await confirm(screen, 'Kalendář');
  await confirm(screen, 'Kalendář');
  await confirm(screen, 'Kontakty');

  const keys = writes(server).map((request) => request.headers.get('Idempotency-Key'));
  expect(keys).toHaveLength(3);
  expect(keys[1]).toBe(keys[0]);
  expect(keys[2]).not.toBe(keys[0]);
});

it('po „Vypnout“ se list zavře, takže druhé ťuknutí není kam; odebrání se pošle jednou', async () => {
  const { screen, server } = await open(() => allGiven);

  await confirm(screen, 'Kalendář');

  expect(buttonNamed(screen, 'Vypnout')).toBeUndefined();
  expect(writes(server)).toHaveLength(1);
});

it('selže čtení po úspěšném vypnutí: vypínač ukazuje potvrzený stav ze zápisu', async () => {
  let reads = 0;
  const { screen } = await open(
    () => (++reads === 1 ? allGiven : 'network'),
    () => ({ status: 200, body: { kind: 'calendar', state: 'revoked', snoozed_until: null } }),
  );

  await confirm(screen, 'Kalendář');

  expect(switchNamed(screen, 'Kalendář')?.props.accessibilityState.checked).toBe(false);
});

it('když se přístupy nenačtou, řekne to a „Zkusit znovu“ je načte', async () => {
  let failing = true;
  const { screen } = await open(() => (failing ? 'network' : allGiven));

  expect(textsOf(screen)).toContain(networkFailure.message);
  expect(switches(screen)).toEqual([]);

  failing = false;
  await press(buttonNamed(screen, 'Zkusit znovu'));

  expect(textsOf(screen)).not.toContain(networkFailure.message);
  expect(switches(screen)).toHaveLength(3);
});

it.each([
  ['none', 'calendar', 'Kalendář'],
  ['declined', 'calendar', 'Kalendář'],
  ['revoked', 'contacts', 'Kontakty'],
] as const)('zapnutí ze stavu %s požádá telefon o %s a po udělení ukáže stav serveru', async (state, kind, label) => {
  let granted = false;
  const { screen, server } = await open(
    () => [{ kind, state: granted ? 'granted' : state, scope: 'member', snoozed_until: null }],
    () => {
      granted = true;
      return { status: 200, body: { kind, state: 'granted', snoozed_until: null } };
    },
  );
  expect(phone[kind]).not.toHaveBeenCalled();
  expect(switchNamed(screen, label)?.props.accessibilityState).toMatchObject({ checked: false, disabled: false });
  await press(switchNamed(screen, label));
  expect(phone[kind]).toHaveBeenCalledOnce();
  expect(writes(server).map(({ method, path }) => [method, path])).toEqual([['PUT', `${GRANTS}/${kind}/grant`]]);
  expect(writes(server)[0]?.headers.get('Idempotency-Key')).toMatch(/^uuid-/);
  expect(reads(server)).toHaveLength(2);
  expect(switchNamed(screen, label)?.props.accessibilityState.checked).toBe(true);
});

it('během žádosti nic nezapíše a vypínače zamkne, po zamítnutí otevře nastavení a dovolí nový pokus', async () => {
  const settings = vi.spyOn(Linking, 'openSettings');
  let finish!: (value: { granted: boolean }) => void;
  phone.calendar.mockImplementationOnce(() => new Promise((resolve) => { finish = resolve; }));
  const { screen, server } = await open(() => nothingGiven, () => 'network');
  await press(switchNamed(screen, 'Kalendář'));
  expect(switches(screen).map((node) => node.props.accessibilityState.disabled)).toEqual([true, true, true]);
  expect(writes(server)).toEqual([]);
  finish({ granted: false });
  await settle();
  expect(textsOf(screen).join(' ')).toContain('Telefon oprávnění nedal');
  await press(buttonNamed(screen, 'Otevřít nastavení'));
  expect(settings).toHaveBeenCalledOnce();
  expect(writes(server)).toEqual([]);
  await press(switchNamed(screen, 'Kalendář'));
  expect(textsOf(screen)).toContain(networkFailure.message);
  expect(buttonNamed(screen, 'Otevřít nastavení')).toBeUndefined();
  expect(switchNamed(screen, 'Kalendář')?.props.accessibilityState.checked).toBe(false);
  await press(switchNamed(screen, 'Kalendář'));
  const keys = writes(server).map(({ headers }) => headers.get('Idempotency-Key'));
  expect(keys).toHaveLength(2);
  expect(keys[1]).toBe(keys[0]);
});

const offeredCalendar = (state: AccessGrant['state'] = 'offered'): AccessGrant[] => [{ ...nothingGiven[1]!, state, snoozed_until: null }, nothingGiven[2]!];

it('nabídnutý přístup má aktivní vypínač bez věty o rozhovoru; zapnutí jde stejnou cestou a vyřízenou kartu ukáže konverzaci hned', async () => {
  let granted = false;
  const client = createQueryClient();
  client.setQueryData(proposalsKey(me.id, COMPANY), []);
  const { screen, server } = await open(
    () => offeredCalendar(granted ? 'granted' : 'offered'),
    () => {
      granted = true;

      return { status: 200, body: { kind: 'calendar', state: 'granted', snoozed_until: null } };
    },
    client,
  );
  expect(switchNamed(screen, 'Kalendář')?.props.accessibilityState).toMatchObject({ checked: false, disabled: false });
  expect(switchNamed(screen, 'Kalendář')?.props.accessibilityHint).not.toContain('v rozhovoru');
  expect(textsOf(screen).join(' ')).not.toContain('v rozhovoru');
  expect(client.getQueryState(proposalsKey(me.id, COMPANY))?.isInvalidated).toBe(false);

  await press(switchNamed(screen, 'Kalendář'));

  expect(phone.calendar).toHaveBeenCalledOnce();
  expect(writes(server).map(({ method, path }) => [method, path])).toEqual([['PUT', `${GRANTS}/calendar/grant`]]);
  expect(switchNamed(screen, 'Kalendář')?.props.accessibilityState.checked).toBe(true);
  expect(client.getQueryState(proposalsKey(me.id, COMPANY))?.isInvalidated).toBe(true);
});

it('nabídnutý přístup, který telefon nedá: nic se nezapíše, karta čeká dál a hlášení je pravdivé', async () => {
  phone.calendar.mockResolvedValueOnce({ granted: false });
  const client = createQueryClient();
  client.setQueryData(proposalsKey(me.id, COMPANY), []);
  const { screen, server } = await open(() => offeredCalendar(), () => ({ status: 200, body: { kind: 'calendar', state: 'granted', snoozed_until: null } }), client);

  await press(switchNamed(screen, 'Kalendář'));

  expect(writes(server)).toEqual([]);
  expect(switchNamed(screen, 'Kalendář')?.props.accessibilityState).toMatchObject({ checked: false, disabled: false });
  expect(textsOf(screen).join(' ')).toContain('Telefon oprávnění nedal');
  expect(buttonNamed(screen, 'Otevřít nastavení')).toBeDefined();
  expect(client.getQueryState(proposalsKey(me.id, COMPANY))?.isInvalidated).toBe(false);
});

it('chyba nativního modulu u nabídnutého přístupu nic neudělí a nic nezapíše', async () => {
  phone.calendar.mockRejectedValueOnce(new Error('native failure'));
  const { screen, server } = await open(() => offeredCalendar());

  await press(switchNamed(screen, 'Kalendář'));

  expect(writes(server)).toEqual([]);
  expect(switchNamed(screen, 'Kalendář')?.props.accessibilityState.checked).toBe(false);
  expect(buttonNamed(screen, 'Otevřít nastavení')).toBeDefined();
});

it('server zapnutí nabídnutého přístupu odmítne: řekne důvod a přístup zůstane nabídnutý', async () => {
  const { screen } = await open(() => offeredCalendar(), () => ({ status: 422, body: { code: 'unknown_access_kind', message: 'Tenhle přístup neznám.' } }));

  await press(switchNamed(screen, 'Kalendář'));

  expect(textsOf(screen)).toContain('Tenhle přístup neznám.');
  expect(switchNamed(screen, 'Kalendář')?.props.accessibilityState).toMatchObject({ checked: false, disabled: false });
});

it('starý build: nabídnutý přístup vypínač nemá a řekne, že zapnout nejde', async () => {
  installNativeProbe(() => false);
  const { screen, server } = await open(() => offeredCalendar());

  expect(switchNamed(screen, 'Kalendář')).toBeUndefined();
  expect(textsOf(screen).filter((text) => text === IMPOSSIBLE)).toHaveLength(2);
  expect(textsOf(screen).join(' ')).not.toContain('v rozhovoru');
  expect(writes(server)).toEqual([]);
});

it('souhlas telefonu sám nestačí, po odmítnutí serverem přístup zůstane vypnutý', async () => {
  const { screen } = await open(() => nothingGiven, () => ({ status: 422, body: { code: 'unknown_access_kind', message: 'Tenhle přístup neznám.' } }));
  await press(switchNamed(screen, 'Kalendář'));
  expect(textsOf(screen)).toContain('Tenhle přístup neznám.');
  expect(switchNamed(screen, 'Kalendář')?.props.accessibilityState).toMatchObject({ checked: false, disabled: false });
  expect(buttonNamed(screen, 'Otevřít nastavení')).toBeUndefined();
});

const notifications = (state: AccessGrant['state']): AccessGrant[] => [{ ...allGiven[0]!, state }];

it('zapnutí oznámení požádá telefon, zapíše přístup a řekne si o push token', async () => {
  let granted = false;
  const { screen, server } = await open(
    () => notifications(granted ? 'granted' : 'none'),
    () => {
      granted = true;

      return { status: 200, body: { kind: 'notifications', state: 'granted', snoozed_until: null } };
    },
  );
  await press(switchNamed(screen, 'Oznámení'));

  expect(phone.notifications).toHaveBeenCalledOnce();
  expect(phone.pushToken).toHaveBeenCalledOnce();
  expect(writes(server).map(({ method, path }) => [method, path])).toEqual([['PUT', `${GRANTS}/notifications/grant`]]);
});

it('odmítnutá oznámení: nic se nezapíše, o token si neřekne a Účet vysvětlí, co se změní a kde je povolit', async () => {
  phone.notifications.mockResolvedValue({ granted: false });
  const { screen, server } = await open(() => notifications('none'));
  await press(switchNamed(screen, 'Oznámení'));

  expect(writes(server)).toEqual([]);
  expect(phone.pushToken).not.toHaveBeenCalled();
  expect(textsOf(screen)).toContain('Telefon oznámení nepovolil, takže ti žádná nepřijdou. Povolit je můžeš v nastavení telefonu.');
  expect(buttonNamed(screen, 'Otevřít nastavení')).toBeDefined();
});

it('povolení platí, i když telefon token nedá', async () => {
  phone.pushToken.mockRejectedValueOnce(new Error('no aps-environment'));
  const { screen, server } = await open(() => notifications('none'), () => ({ status: 200, body: { kind: 'notifications', state: 'granted', snoozed_until: null } }));
  await press(switchNamed(screen, 'Oznámení'));

  expect(writes(server)).toHaveLength(1);
});

it('vypnutí oznámení řekne, co přestane, a odebere přístup na serveru', async () => {
  let revoked = false;
  const { screen, server } = await open(
    () => notifications(revoked ? 'revoked' : 'granted'),
    () => {
      revoked = true;

      return { status: 200, body: { kind: 'notifications', state: 'revoked', snoozed_until: null } };
    },
  );
  await press(switchNamed(screen, 'Oznámení'));
  expect(textsOf(screen)).toEqual(expect.arrayContaining(['Vypnout přístup: Oznámení?', 'Bára ti přestane posílat oznámení. Co je nového, uvidíš, až otevřeš aplikaci.']));
  expect(writes(server)).toEqual([]);

  await press(buttonNamed(screen, 'Vypnout'));
  expect(writes(server).map(({ method, path }) => [method, path])).toEqual([['DELETE', `${GRANTS}/notifications`]]);
  const notes = ['Bára ti pošle oznámení, když od tebe něco potřebuje nebo pro tebe má zprávu.', 'Oznámení teď nechodí. Co je nového, uvidíš, až otevřeš aplikaci.', IN_PHONE_SETTINGS];
  // Oznámení z telefonu nic nečtou: žádná věta o tom, co Bára nevidí, ani prázdný řádek místo ní.
  expect(switchNamed(screen, 'Oznámení')?.props.accessibilityHint).toBe(notes.join(' '));
  const texts = textsOf(screen);
  expect(texts.slice(texts.indexOf(notes[0]!), texts.indexOf(notes[0]!) + notes.length)).toEqual(notes);
});

it('sestavení bez modulu oznámení se telefonu na jejich stav neptá', async () => {
  installNativeProbe(() => false);
  await open(() => notifications('granted'));

  expect(phone.permissionReads).toBe(0);
});

it('oznámení vypnutá v telefonu Účet ohlásí s cestou do nastavení; povolená neříkají nic navíc', async () => {
  phone.permission = { granted: false, status: 'denied', canAskAgain: false };
  const off = await open(() => notifications('granted'));
  expect(textsOf(off.screen)).toContain('Oznámení jsou v telefonu vypnutá, takže ti žádná nepřijdou. Zapneš je v nastavení telefonu.');
  expect(buttonNamed(off.screen, 'Otevřít nastavení')).toBeDefined();

  phone.permission = { granted: true, status: 'granted', canAskAgain: true };
  const on = await open(() => notifications('granted'));
  expect(buttonNamed(on.screen, 'Otevřít nastavení')).toBeUndefined();
});

it('telefon, který se na oznámení ještě neptal, je povolí odsud a hlášení zmizí', async () => {
  phone.permission = { granted: false, status: 'undetermined', canAskAgain: true };
  phone.notifications.mockImplementationOnce(async () => (phone.permission = { granted: true, status: 'granted', canAskAgain: true }));
  const { screen } = await open(() => notifications('granted'));
  expect(textsOf(screen)).toContain('Na tomhle telefonu ještě nemáš oznámení povolená, takže ti sem žádná nepřijdou.');

  await press(buttonNamed(screen, 'Povolit'));

  expect(phone.notifications).toHaveBeenCalledOnce();
  expect(textsOf(screen)).not.toContain('Na tomhle telefonu ještě nemáš oznámení povolená, takže ti sem žádná nepřijdou.');
});
