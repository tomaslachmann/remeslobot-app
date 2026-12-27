import { Linking } from 'react-native';
import { QueryClientProvider } from '@tanstack/react-query';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { installNativeProbe } from '@/access/nativeAccess';
import { allGiven, nothingGiven } from '@/account/accessGrants/accessFixtures';
import { AccessGrantsSection } from '@/account/accessGrants/AccessGrantsSection';
import type { AccessGrant } from '@/account/accessGrants/kinds/accessKind';
import { proposalsKey } from '@/conversation/proposals/proposalSource';
import { createQueryClient } from '@/query/createQueryClient';
import { settle } from '@/testSupport/conversationScreen';
import { me, type Recorded } from '@/testSupport/fakeServer';
import { fakeServices } from '@/testSupport/fakeServices';
import { resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, renderNative, tap, textsOf, touchableOf, unmountAll } from '@/testSupport/renderNative';
import { provideServices } from '@/testSupport/servicesMock';
import { ContactsSyncRunner } from './useContactsSync';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

/* Synchronizace kontaktů v aplikaci (#238): kdy se spustí, co ukáže Účet při chybě sítě, omezeném přístupu iOS a odebraném oprávnění. */

type Privileges = 'all' | 'limited' | 'none';
const phone = vi.hoisted(() => ({
  privileges: 'all' as Privileges,
  asked: true,
  numbers: ['603 118 427'] as string[],
  broken: null as Error | null,
  picked: 0,
  kept: new Map<string, string>(),
  request: vi.fn(async () => {
    phone.asked = true;

    return { granted: true };
  }),
}));
vi.mock('expo-calendar', () => ({ requestCalendarPermissions: async () => ({ granted: true }) }));
vi.mock('expo-notifications', () => ({ getPermissionsAsync: async () => ({ granted: true, status: 'granted' }) }));
vi.mock('expo-contacts', () => ({
  requestPermissionsAsync: phone.request,
  getPermissionsAsync: async () =>
    phone.asked ? { granted: phone.privileges !== 'none', status: phone.privileges === 'none' ? 'denied' : 'granted', accessPrivileges: phone.privileges } : { granted: false, status: 'undetermined' },
  ContactField: { PHONES: 'phones' },
  Contact: {
    getAllDetails: async () => {
      if (phone.broken !== null) throw phone.broken;

      return phone.numbers.map((number, index) => ({ id: `contact-${index}`, phones: [{ id: `phone-${index}`, number }] }));
    },
    presentAccessPicker: async () => {
      phone.picked++;
      phone.numbers = [...phone.numbers, '603 118 428'];

      return [];
    },
  },
}));
vi.mock('expo-crypto', () => ({
  CryptoDigestAlgorithm: { SHA256: 'SHA-256' },
  digest: (algorithm: string, data: Uint8Array<ArrayBuffer>) => crypto.subtle.digest(algorithm, data),
}));
vi.mock('expo-secure-store', () => ({
  AFTER_FIRST_UNLOCK_THIS_DEVICE_ONLY: 0,
  getItemAsync: async (key: string) => phone.kept.get(key) ?? null,
  setItemAsync: async (key: string, value: string) => void phone.kept.set(key, value),
  deleteItemAsync: async (key: string) => void phone.kept.delete(key),
}));

beforeEach(() => {
  resetNativeSystem();
  Object.assign(phone, { privileges: 'all', asked: true, numbers: ['603 118 427'], broken: null, picked: 0 });
  phone.request.mockClear();
  phone.kept.clear();
  installNativeProbe(() => true);
});
afterEach(async () => {
  installNativeProbe(() => false);
  await unmountAll();
  vi.restoreAllMocks();
});

const COMPANY = me.companies[0]!.id;
const GRANTS = `/companies/${COMPANY}/access-grants`;
const CONTACTS = `/companies/${COMPANY}/contacts`;
const FAILED = 'Kontakty se Báře nepodařilo předat. Zkus to znovu.';
const LIMITED = 'Bára zná jen kontakty vybrané v telefonu.';
const NO_PERMISSION = 'Telefon Báře kontakty nedává. Povol je v nastavení telefonu.';
const UNASKED = 'Tenhle telefon Báře kontakty ještě nepovolil.';

/** Karta nabídky kontaktů ve výpisu návrhů; synchronizace z ní čte jen druh a přístup. */
const contactsOffer = { id: 'p-access', type: 'question', payload: { kind: 'access_offer', access: 'contacts' } };

type SyncBody = { access: Privileges; added: string[]; version: number; reset?: boolean };

/** Účet (oddíl Přístupy), nebo jen běh na pozadí vedle rozhovoru, nad serverem s přístupy a kontakty. */
async function open(grants: AccessGrant[], { account = true } = {}) {
  const world = { grants, version: 0, access: 'none' as Privileges, offline: false, beforeKey: Promise.resolve() };
  const { server, services } = fakeServices(async (request: Recorded) => {
    if (request.path === '/me') return { status: 200, body: me };
    if (request.method === 'GET' && request.path === GRANTS) return { status: 200, body: { grants: world.grants } };
    if (request.path === `${GRANTS}/contacts/grant`) {
      world.grants = allGiven;

      return { status: 200, body: { kind: 'contacts', state: 'granted', snoozed_until: null } };
    }
    if (request.path === `${CONTACTS}/key`) await world.beforeKey;
    if (request.path === `${CONTACTS}/key`) return { status: 200, body: { key_hex: 'ab'.repeat(32), algorithm: 'HMAC-SHA256' } };
    if (request.path === CONTACTS) {
      if (request.method === 'PUT') {
        if (world.offline) return 'network';
        world.access = (request.body as SyncBody).access;
        world.version++;
      }

      return { status: 200, body: { access: world.access, version: world.version, phone_region: 'CZ' } };
    }

    return { status: 404 };
  });
  provideServices(services);
  await services.session.signedIn('t-1');
  const client = createQueryClient();
  const screen = await renderNative(
    <QueryClientProvider client={client}>{account ? <AccessGrantsSection companyId={COMPANY} /> : <ContactsSyncRunner companyId={COMPANY} />}</QueryClientProvider>,
  );
  await wait();
  const syncs = () => server.requests.filter((request) => request.method === 'PUT' && request.path === CONTACTS).map((request) => request.body as SyncBody);

  return { screen, server, client, world, syncs };
}

/** Synchronizace má řadu kroků (čtení, otisky, dávky): počká, až doběhnou. */
const wait = async () => {
  for (let round = 0; round < 8; round++) await settle();
};
const press = async (target: Parameters<typeof tap>[0]) => {
  await tap(target);
  await wait();
};

it('s uděleným přístupem pošle kontakty hned po otevření a Účet k tomu nic neříká', async () => {
  const { screen, syncs } = await open(allGiven);

  expect(syncs()).toEqual([{ access: 'all', added: [expect.stringMatching(/^[a-f0-9]{64}$/)], removed: [], version: 0, reset: true }]);
  expect(textsOf(screen)).not.toEqual(expect.arrayContaining([FAILED]));
  expect(buttonNamed(screen, 'Zkusit znovu')).toBeUndefined();
});

it('bez uděleného přístupu kontakty nečte ani neposílá; po zapnutí v Účtu je pošle', async () => {
  const { screen, server, syncs } = await open(nothingGiven);
  expect(server.requests.filter((request) => request.path.startsWith(CONTACTS))).toEqual([]);

  await press(touchableOf(screen).find((node) => node.props.accessibilityRole === 'switch' && node.props.accessibilityLabel === 'Kontakty'));

  expect(phone.request).toHaveBeenCalled();
  expect(syncs()).toHaveLength(1);
});

it('po „Povolit“ na kartě nabídky v rozhovoru se kontakty pošlou bez otevření Účtu', async () => {
  const { client, world, syncs } = await open(nothingGiven, { account: false });
  const listed = async (proposals: readonly unknown[]) => {
    client.setQueryData(proposalsKey(me.id, COMPANY), proposals);
    await wait();
  };
  await listed([contactsOffer]);
  await listed([]);
  expect(syncs()).toEqual([]);

  // Server „Povolit“ provede až chvíli po odpovědi; přístup přinese další obnova výpisu.
  world.grants = allGiven;
  await listed([]);

  expect(syncs()).toHaveLength(1);
});

it('bez karty nabídky kontaktů obnovy výpisu návrhů přístupy znovu nečtou', async () => {
  const { client, server } = await open(nothingGiven, { account: false });
  const reads = () => server.requests.filter((request) => request.path === GRANTS).length;
  expect(reads()).toBe(1);

  for (let round = 0; round < 3; round++) {
    client.setQueryData(proposalsKey(me.id, COMPANY), []);
    await wait();
  }

  expect(reads()).toBe(1);
});

it('přístup odebraný jinde: zastaralá obrazovka nic nepošle a přístupy si načte znovu', async () => {
  const { client, world, screen, syncs } = await open(allGiven);
  world.grants = nothingGiven;
  phone.numbers = ['603 118 428'];

  await client.invalidateQueries({ predicate: (query) => query.queryKey.includes('contacts-sync') });
  await wait();

  expect(syncs()).toHaveLength(1);
  const contacts = touchableOf(screen).find((node) => node.props.accessibilityRole === 'switch' && node.props.accessibilityLabel === 'Kontakty');
  expect(contacts?.props.accessibilityState).toMatchObject({ checked: false });
});

it('chyba čtení kontaktů se do logu zapíše bez textu, který by mohl nést údaje z kontaktů', async () => {
  const warned = vi.spyOn(console, 'warn').mockImplementation(() => undefined);
  phone.broken = new Error('Contact Jan Novák 603 118 427 failed');
  const { screen, syncs } = await open(allGiven);

  expect(textsOf(screen)).toContain(FAILED);
  expect(syncs()).toEqual([]);
  expect(warned).toHaveBeenCalled();
  expect(warned.mock.calls.flat().map((part) => (part instanceof Error ? part.message : String(part))).join(' ')).not.toMatch(/Novák|603/);
});

it('zrušený dotaz (odhlášení maže cache) už žádnou dávku nepošle', async () => {
  const { client, world, syncs } = await open(nothingGiven, { account: false });
  let release = () => {};
  world.beforeKey = new Promise<void>((resolve) => (release = resolve));
  world.grants = allGiven;
  await client.invalidateQueries();
  await wait();

  client.clear();
  release();
  await wait();

  expect(syncs()).toEqual([]);
});

it('výpadek sítě ukáže s tlačítkem; nic neodkládá a „Zkusit znovu“ pošle kontakty po obnovení spojení', async () => {
  const opened = await open(nothingGiven);
  opened.world.offline = true;
  opened.world.grants = allGiven;
  await opened.client.invalidateQueries();
  await wait();

  expect(textsOf(opened.screen)).toContain(FAILED);
  expect(opened.world.version).toBe(0);
  expect(phone.kept.size).toBe(0);

  opened.world.offline = false;
  await wait();
  expect(opened.world.version).toBe(0);

  await press(buttonNamed(opened.screen, 'Zkusit znovu'));
  expect(opened.world.version).toBe(1);
  expect(textsOf(opened.screen)).not.toContain(FAILED);
});

it('omezený přístup iOS řekne, že Bára zná jen vybrané kontakty; „Vybrat další“ otevře výběr a pošle nový výběr', async () => {
  phone.privileges = 'limited';
  const { screen, syncs } = await open(allGiven);

  expect(textsOf(screen)).toContain(LIMITED);
  expect(syncs()).toMatchObject([{ access: 'limited', reset: true }]);

  await press(buttonNamed(screen, 'Vybrat další'));

  expect(phone.picked).toBe(1);
  expect(syncs().map(({ access, added }) => [access, added.length])).toEqual([['limited', 1], ['limited', 2]]);
});

it('oprávnění odebrané v nastavení telefonu: server dostane `none` a Účet nabídne nastavení', async () => {
  const { screen, client, syncs } = await open(allGiven);
  phone.privileges = 'none';
  await client.invalidateQueries();
  await wait();

  expect(syncs()[1]).toMatchObject({ access: 'none', added: [] });
  expect(textsOf(screen)).toContain(NO_PERMISSION);

  const openSettings = vi.spyOn(Linking, 'openSettings');
  await press(buttonNamed(screen, 'Otevřít nastavení'));
  expect(openSettings).toHaveBeenCalled();
});

it('nový telefon s přístupem uděleným odjinud nic nesmaže; Účet nabídne „Povolit“ a po souhlasu telefonu kontakty pošle', async () => {
  phone.asked = false;
  const { screen, syncs } = await open(allGiven);

  expect(syncs()).toEqual([]);
  expect(textsOf(screen)).toContain(UNASKED);
  expect(textsOf(screen)).not.toContain(NO_PERMISSION);

  await press(buttonNamed(screen, 'Povolit'));

  expect(phone.request).toHaveBeenCalledTimes(1);
  expect(syncs()).toMatchObject([{ access: 'all', reset: true }]);
  expect(textsOf(screen)).not.toContain(UNASKED);
});

it('sestavení aplikace bez modulu kontaktů nesynchronizuje', async () => {
  installNativeProbe(() => false);
  const { server } = await open(allGiven);

  expect(server.requests.filter((request) => request.path.startsWith(CONTACTS))).toEqual([]);
});
