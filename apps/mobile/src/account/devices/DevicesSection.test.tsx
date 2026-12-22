import { QueryClientProvider } from '@tanstack/react-query';
import type { TestInstance } from 'test-renderer';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import signOutVectors from '../../../../../packages/contracts/signatures/device-sign-out.json';
import { networkFailure } from '@/api/rejection';
import { createQueryClient } from '@/query/createQueryClient';
import { SigningFailure, type DeviceSigner } from '@/signature/deviceSigner';
import { signDeviceSignOut } from '@/signature/deviceSignOutSignature';
import { settle } from '@/testSupport/conversationScreen';
import { me, type Recorded } from '@/testSupport/fakeServer';
import { fakeServices } from '@/testSupport/fakeServices';
import { resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, readableOf, renderNative, tap, textsOf, touchableOf, unmountAll } from '@/testSupport/renderNative';
import { provideServices } from '@/testSupport/servicesMock';
import { lostPhone, now, secondPhone, signedOutPhone, thisPhone } from './deviceFixtures';
import { DevicesSection } from './DevicesSection';
import type { OwnDevice } from './useDevices';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

/* Oddíl Zařízení v Účtu (#1632, UC-5): seznam a odhlášení cizího zařízení potvrzené podpisem tohoto telefonu. */

beforeEach(() => {
  resetNativeSystem();
  vi.useFakeTimers({ toFake: ['Date'] });
  vi.setSystemTime(now);
});
afterEach(async () => {
  await unmountAll();
  vi.useRealTimers();
});

const SIGN_OUT_LOST = `/devices/${lostPhone.id}/sign-out`;
const SIGN_OUT_SECOND = 'Odhlásit iPhone, Naposledy použito dnes 7:15';
const SIGN_OUT_LOST_LABEL = 'Odhlásit Android, Naposledy použito 17. 12. 14:02';
const CONFIRM = 'Potvrdit a odhlásit';

type Reply = { status: number; body?: unknown } | 'network';

/** Telefon s klíčem, který zapisuje, co a proč podepsal; `fails` = podpis v telefonu selže tímhle kódem. */
function phone(fails?: SigningFailure['code']) {
  const signed: { message: string; reason: string }[] = [];
  const signer: DeviceSigner = {
    supported: true,
    publicKey: async () => 'public-key',
    sign: async (message, reason) => {
      if (fails !== undefined) throw new SigningFailure(fails);
      signed.push({ message, reason });

      return 'signature-1';
    },
  };

  return { signer, signed };
}

/** Server s údaji o zařízeních; `list` se čte při každém načtení seznamu, `signOut` odpovídá na odhlášení. */
async function open(list: () => OwnDevice[] | 'network', signOut: () => Reply = () => ({ status: 200, body: { signed_out: true } }), signer?: DeviceSigner) {
  const { server, services, signing } = fakeServices((request: Recorded): Reply => {
    if (request.path === '/me') return { status: 200, body: me };
    if (request.method === 'GET' && request.path === '/devices') {
      const devices = list();

      return devices === 'network' ? 'network' : { status: 200, body: { devices } };
    }
    if (request.method === 'PUT' && request.path.startsWith('/devices/')) return { status: 200, body: { id: 'device-1' } };
    if (request.method === 'POST' && request.path.startsWith('/devices/') && request.path.endsWith('/sign-out')) return signOut();

    return { status: 404 };
  });
  if (signer !== undefined) signing.current = signer;
  provideServices(services);
  await services.session.signedIn('t-1');
  const screen = await renderNative(
    <QueryClientProvider client={createQueryClient()}>
      <DevicesSection />
    </QueryClientProvider>,
  );
  await settle();

  return { screen, server, services };
}

const labels = (screen: TestInstance) => readableOf(screen).map((node) => String(node.props.accessibilityLabel));
const buttonsOf = (screen: TestInstance) => touchableOf(screen).filter((node) => node.props.accessibilityRole === 'button');
const posts = (server: Awaited<ReturnType<typeof open>>['server']) => server.requests.filter(({ method }) => method === 'POST');
const reads = (server: Awaited<ReturnType<typeof open>>['server']) => server.requests.filter(({ method, path }) => method === 'GET' && path === '/devices');
const press = async (screen: TestInstance, label: string) => {
  await tap(buttonNamed(screen, label));
  await settle();
};

it('ukáže zařízení s platformou, posledním použitím a „Tento telefon“; odhlášené zařízení nemá tlačítko', async () => {
  const { screen, server } = await open(() => [thisPhone, secondPhone, lostPhone, signedOutPhone]);

  expect(reads(server)).toHaveLength(1);
  expect(labels(screen)).toEqual(
    expect.arrayContaining(['iPhone, Naposledy použito dnes 17:58, Tento telefon', 'iPhone, Naposledy použito dnes 7:15', 'Android, Naposledy použito 17. 12. 14:02', 'iPhone, Odhlášené']),
  );
  expect(buttonNamed(screen, SIGN_OUT_SECOND)).toBeDefined();
  expect(buttonNamed(screen, SIGN_OUT_LOST_LABEL)).toBeDefined();
  expect(buttonsOf(screen)).toHaveLength(2);
});

it('jediné zařízení je tento telefon a nemá tlačítko', async () => {
  const { screen } = await open(() => [thisPhone], undefined, phone().signer);

  expect(labels(screen)).toContain('iPhone, Naposledy použito dnes 17:58, Tento telefon');
  expect(buttonsOf(screen)).toEqual([]);
});

it('„Odhlásit“ nic neodešle, jen otevře list; zavření nic nepodepíše', async () => {
  const keys = phone();
  const { screen, server } = await open(() => [thisPhone, lostPhone], undefined, keys.signer);

  await press(screen, SIGN_OUT_LOST_LABEL);
  expect(textsOf(screen)).toEqual(expect.arrayContaining(['Odhlásit zařízení?', 'Odhlášení potvrdíš kódem telefonu.']));
  expect(posts(server)).toEqual([]);

  await press(screen, 'Zrušit');
  expect(textsOf(screen)).not.toContain('Odhlásit zařízení?');
  expect(keys.signed).toEqual([]);
  expect(posts(server)).toEqual([]);
});

it.each([
  ['faceId', 'Odhlášení potvrdíš Face ID nebo kódem telefonu.'],
  ['fingerprint', 'Odhlášení potvrdíš otiskem nebo kódem telefonu.'],
] as const)('list jmenuje ověření podle telefonu (%s)', async (method, text) => {
  const { screen, services } = await open(() => [thisPhone, lostPhone], undefined, phone().signer);
  vi.spyOn(services.biometricLock, 'confirmationMethod').mockReturnValue(method);

  await press(screen, SIGN_OUT_LOST_LABEL);
  expect(textsOf(screen)).toContain(text);
});

it('„Podepsat a odhlásit“ pošle odhlášení s podpisem zprávy z kontraktu, seznam se načte znovu a zařízení je odhlášené', async () => {
  const keys = phone();
  let signedOut = false;
  const { screen, server } = await open(
    () => [thisPhone, signedOut ? { ...lostPhone, last_used_at: null } : lostPhone],
    () => {
      signedOut = true;

      return { status: 200, body: { signed_out: true } };
    },
    keys.signer,
  );

  await press(screen, SIGN_OUT_LOST_LABEL);
  await press(screen, CONFIRM);

  const [post] = posts(server);
  expect(post?.path).toBe(SIGN_OUT_LOST);
  expect(post?.body).toEqual({ signed_in_at: lostPhone.signed_in_at, signature: 'signature-1' });
  expect(post?.headers.get('Idempotency-Key')).toMatch(/^uuid-/);
  expect(keys.signed).toEqual([
    { message: `{"action":"sign_out_device","device_id":"${lostPhone.id}","signed_in_at":"${lostPhone.signed_in_at}","user_id":"${me.id}"}`, reason: 'Potvrdit odhlášení zařízení' },
  ]);
  expect(reads(server)).toHaveLength(2);
  expect(labels(screen)).toContain('Android, Odhlášené');
  expect(buttonNamed(screen, SIGN_OUT_LOST_LABEL)).toBeUndefined();
});

it('zařízení, které se mezitím samo odhlásilo, jen zmizí z tlačítek: seznam se načte znovu', async () => {
  let gone = false;
  const { screen, server } = await open(
    () => [thisPhone, gone ? { ...lostPhone, last_used_at: null } : lostPhone],
    () => {
      gone = true;

      return { status: 200, body: { signed_out: false } };
    },
    phone().signer,
  );

  await press(screen, SIGN_OUT_LOST_LABEL);
  await press(screen, CONFIRM);

  expect(reads(server)).toHaveLength(2);
  expect(labels(screen)).toContain('Android, Odhlášené');
});

it.each([
  ['cancelled', 'Potvrzení se nedokončilo, nic se neodhlásilo.'],
  ['unavailable', 'Telefon to teď neumí potvrdit. Nastav si v telefonu kód.'],
  ['failed', 'Ověření v telefonu se nepovedlo, nic se neodhlásilo. Zkus to znovu.'],
] as const)('podpis v telefonu %s nic neodešle, řekne proč a zařízení zůstává přihlášené', async (code, message) => {
  const { screen, server } = await open(() => [thisPhone, lostPhone], undefined, phone(code).signer);

  await press(screen, SIGN_OUT_LOST_LABEL);
  await press(screen, CONFIRM);

  expect(posts(server)).toEqual([]);
  expect(textsOf(screen)).toContain(message);
  expect(buttonNamed(screen, SIGN_OUT_LOST_LABEL)).toBeDefined();
});

it('telefon, který podepisovat neumí, list nedostane: odhlášení nic neodešle a řekne proč', async () => {
  const { screen, server } = await open(() => [thisPhone, lostPhone]);

  await press(screen, SIGN_OUT_LOST_LABEL);

  expect(textsOf(screen)).toContain('Odhlásit jiné zařízení zatím umí jen iPhone, nic se neodhlásilo.');
  expect(textsOf(screen)).not.toContain('Odhlásit zařízení?');
  expect(posts(server)).toEqual([]);
});

it('server podpis odmítne: řekne to a nic se nezměnilo; výpadek sítě řekne větu o spojení', async () => {
  let reply: Reply = { status: 422, body: { code: 'rejected_signature', message: 'Podpis neplatí.' } };
  const { screen } = await open(() => [thisPhone, lostPhone], () => reply, phone().signer);

  await press(screen, SIGN_OUT_LOST_LABEL);
  await press(screen, CONFIRM);
  expect(textsOf(screen)).toContain('Potvrzení z tohohle telefonu neprošlo, nic se neodhlásilo. Když se to opakuje, odhlas se a přihlas znovu.');

  reply = 'network';
  await press(screen, SIGN_OUT_LOST_LABEL);
  await press(screen, CONFIRM);
  expect(textsOf(screen)).toContain(networkFailure.message);
  expect(buttonNamed(screen, SIGN_OUT_LOST_LABEL)).toBeDefined();
});

it('když se zařízení nenačtou, řekne to a „Zkusit znovu“ je načte', async () => {
  let failing = true;
  const { screen } = await open(() => (failing ? 'network' : [thisPhone, lostPhone]));

  expect(textsOf(screen)).toContain(networkFailure.message);
  expect(buttonNamed(screen, SIGN_OUT_LOST_LABEL)).toBeUndefined();

  failing = false;
  await press(screen, 'Zkusit znovu');

  expect(textsOf(screen)).not.toContain(networkFailure.message);
  expect(buttonNamed(screen, SIGN_OUT_LOST_LABEL)).toBeDefined();
});

it('podpis odhlášení jiného zařízení sedí s vektorem kontraktu', async () => {
  const [vector] = signOutVectors.vectors;
  const keys = phone();

  await signDeviceSignOut(keys.signer, { userId: vector!.user_id.toUpperCase(), deviceId: vector!.device_id.toUpperCase(), signedInAt: vector!.signed_in_at, reason: 'x' });

  expect(keys.signed.map(({ message }) => message)).toEqual([vector!.signed_message]);
});

it('bez přihlášeného uživatele není koho podepsat: nic se nepodepíše ani neodešle', async () => {
  const keys = phone();
  const { screen, server, services } = await open(() => [thisPhone, lostPhone], undefined, keys.signer);

  await press(screen, SIGN_OUT_LOST_LABEL);
  await services.session.expire();
  await press(screen, CONFIRM);

  expect(keys.signed).toEqual([]);
  expect(posts(server)).toEqual([]);
});
