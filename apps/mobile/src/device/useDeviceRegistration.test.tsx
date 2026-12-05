import { focusManager } from '@tanstack/react-query';
import { act } from 'react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { fakeServices } from '@/testSupport/fakeServices';
import { resetNativeSystem } from '@/testSupport/nativeMock';
import { renderNative, unmountAll } from '@/testSupport/renderNative';
import { provideServices } from '@/testSupport/servicesMock';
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

/** Přihlášený telefon s klíčem; `failures` PUT registrace selže tolikrát po sobě. */
async function phone(failures: number) {
  let left = failures;
  const fake = fakeServices(() => (left-- > 0 ? 'network' : { status: 200, body: { id: 'device-1' } }));
  fake.services.signer = { supported: true, publicKey: async () => 'spki-1', sign: async () => 'sig' };
  fake.services.signingKey = new SigningKeyRegistration(fake.services.api, fake.services.device, fake.services.signer, fake.services.newUuid);
  provideServices(fake.services);
  await renderNative(<Registered />);
  await settle();
  const puts = () => fake.server.requests.filter(({ method, path }) => method === 'PUT' && path === '/devices/device-1');

  return { puts };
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
