import { focusManager } from '@tanstack/react-query';
import { act } from 'react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { fakeServices } from '@/testSupport/fakeServices';
import { resetNativeSystem } from '@/testSupport/nativeMock';
import { renderNative, unmountAll } from '@/testSupport/renderNative';
import { provideServices } from '@/testSupport/servicesMock';
import { PushToken } from './push/PushToken';
import { SigningKeyRegistration } from './SigningKeyRegistration';
import { useDeviceRegistration } from './useDeviceRegistration';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

beforeEach(() => resetNativeSystem());
afterEach(async () => {
  focusManager.setFocused(undefined);
  await unmountAll();
});

const settle = () => act(async () => void (await new Promise((resolve) => setTimeout(resolve, 0))));

function Registered() {
  useDeviceRegistration();

  return null;
}

/** Přihlášený telefon s klíčem; `failures` PUT registrace selže tolikrát po sobě. Token hlásí po každém čtení jako skutečný telefon. */
async function phone(failures: number, token: string | null = null) {
  const push = { token, listeners: new Set<(token: string) => void>() };
  // Strop hlášení: registrace, která by se tokenem spouštěla dokola, test shodí počtem, ne zaseknutím.
  let reports = 0;
  const report = () => push.token !== null && ++reports <= 10 && push.listeners.forEach((listener) => listener(push.token as string));
  let left = failures;
  const fake = fakeServices(() => (left-- > 0 ? 'network' : { status: 200, body: { id: 'device-1' } }));
  fake.services.signer = { supported: true, publicKey: async () => 'spki-1', sign: async () => 'sig' };
  fake.services.pushToken = new PushToken(
    {
      token: async () => {
        report();

        return push.token;
      },
      onToken: (listener) => {
        push.listeners.add(listener);

        return () => void push.listeners.delete(listener);
      },
    },
    fake.store,
  );
  fake.services.signingKey = new SigningKeyRegistration(fake.services.api, fake.services.device, fake.services.signer, fake.services.pushToken, fake.services.newUuid);
  provideServices(fake.services);
  await renderNative(<Registered />);
  await settle();
  const puts = () => fake.server.requests.filter(({ method, path }) => method === 'PUT' && path === '/devices/device-1');

  const tokens = () => puts().map(({ body }) => (body as { push_token: string | null }).push_token);

  return { puts, tokens, push, report };
}

const foreground = async () => {
  await act(async () => {
    focusManager.setFocused(false);
    focusManager.setFocused(true);
  });
  await settle();
};

it('po startu se zařízení zaregistruje i s veřejným klíčem', async () => {
  const { puts } = await phone(0);

  expect(puts().map(({ body }) => body)).toEqual([{ platform: 'ios', push_token: null, signing_public_key: 'spki-1' }]);
});

it('registrace, která na slabém signálu neprošla, se zkouší po návratu do popředí, dokud neprojde', async () => {
  const { puts } = await phone(2);

  await foreground();
  expect(puts()).toHaveLength(2);
  await foreground();
  expect(puts()).toHaveLength(3);
  await foreground();
  expect(puts()).toHaveLength(3);
});

it('s povolenými oznámeními jde s registrací push token a hlášení telefonu o témž tokenu nic neopakuje', async () => {
  const { puts, tokens } = await phone(0, 'apns-1');
  await settle();
  await foreground();

  expect(tokens()).toEqual(['apns-1']);
  expect(puts()[0]?.body).toMatchObject({ signing_public_key: 'spki-1' });
});

it('token, který telefon ohlásí po povolení oznámení nebo po výměně systémem, se zaregistruje hned', async () => {
  const { tokens, push, report } = await phone(0);
  push.token = 'apns-1';
  await act(async () => void report());
  await settle();
  push.token = 'apns-2';
  await act(async () => void report());
  await settle();

  expect(tokens()).toEqual([null, 'apns-1', 'apns-2']);
});

it('oznámení povolená nebo vypnutá v nastavení telefonu se projeví po návratu do popředí', async () => {
  const { tokens, push } = await phone(0);
  push.token = 'apns-1';
  await foreground();
  push.token = null;
  await foreground();

  expect(tokens()).toEqual([null, 'apns-1', null]);
});

it('odchod do pozadí o token nežádá, zeptá se až návrat', async () => {
  const { tokens, push } = await phone(0);
  push.token = 'apns-1';
  await act(async () => focusManager.setFocused(false));
  await settle();
  expect(tokens()).toEqual([null]);

  await act(async () => focusManager.setFocused(true));
  await settle();
  expect(tokens()).toEqual([null, 'apns-1']);
});

it('registrace s tokenem, která neprošla, se neopakuje dokola; počká na návrat do popředí', async () => {
  const { tokens } = await phone(1, 'apns-1');
  await settle();
  await settle();
  expect(tokens()).toEqual(['apns-1']);

  await foreground();
  expect(tokens()).toEqual(['apns-1', 'apns-1']);
});

it('po odhlášení (obrazovka zmizí) už telefon tokenem nic nespustí', async () => {
  const { push } = await phone(0, 'apns-1');
  expect(push.listeners.size).toBe(1);
  await unmountAll();

  expect(push.listeners.size).toBe(0);
});
