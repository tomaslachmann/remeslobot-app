import { describe, expect, it } from 'vitest';
import { requestKey } from '@/api/idempotency/RequestKey';
import { fakeServer, memoryStore } from '@/testSupport/fakeServer';
import type { DeviceSigner } from '@/signature/deviceSigner';
import { DeviceIdentity } from './DeviceIdentity';
import { registerDevice } from './registerDevice';
import { SigningKeyRegistration } from './SigningKeyRegistration';

describe('zařízení', () => {
  it('ID zařízení vznikne jednou a přežije restart aplikace', async () => {
    const store = memoryStore();
    const first = await new DeviceIdentity(store, () => 'device-1', 'android').current();
    const afterRestart = await new DeviceIdentity(store, () => 'device-2', 'android').current();

    expect(first).toEqual({ id: 'device-1', platform: 'android' });
    expect(afterRestart).toEqual(first);
  });

  it('po přihlášení se zařízení zaregistruje s push tokenem', async () => {
    const server = fakeServer(() => ({ status: 200, body: { id: 'device-1' } }));
    server.setToken('t-1');
    const identity = new DeviceIdentity(memoryStore({ 'device.id': 'device-1' }), () => 'x', 'ios');

    expect(await registerDevice(server.api, identity, 'apns-token', requestKey(() => 'registration-key'))).toBe(true);
    expect(server.requests[0]).toMatchObject({ method: 'PUT', path: '/devices/device-1', body: { platform: 'ios', push_token: 'apns-token' } });
    expect(server.requests[0]?.headers.get('Authorization')).toBe('Bearer t-1');
    expect(server.requests[0]?.headers.get('Idempotency-Key')).toBe('registration-key');
  });

  it('veřejný podpisový klíč jde s registrací; bez klíče pole chybí a klíč na serveru se nemění', async () => {
    const server = fakeServer(() => ({ status: 200, body: { id: 'device-1' } }));
    const identity = new DeviceIdentity(memoryStore({ 'device.id': 'device-1' }), () => 'x', 'ios');

    await registerDevice(server.api, identity, null, requestKey(() => 'k-1'), 'MFkw-spki');
    await registerDevice(server.api, identity, null, requestKey(() => 'k-2'), null);

    expect(server.requests[0]?.body).toEqual({ platform: 'ios', push_token: null, signing_public_key: 'MFkw-spki' });
    expect(server.requests[1]?.body).toEqual({ platform: 'ios', push_token: null });
  });

  it('jiný klíč téhož zařízení server odmítne a registrace neprojde', async () => {
    const server = fakeServer(() => ({ status: 422, body: { code: 'signing_key_exists', message: 'Zařízení už klíč má.' } }));
    const identity = new DeviceIdentity(memoryStore({ 'device.id': 'device-1' }), () => 'x', 'ios');

    expect(await registerDevice(server.api, identity, null, requestKey(() => 'k-1'), 'jiny-klic')).toBe(false);
  });
});

describe('registrace podpisového klíče', () => {
  type Reply = { status: number; body?: unknown } | 'network';

  /** Registrace nad falešným serverem; `replies` odpovídají na PUT po řadě, pak 200. */
  function registration(replies: Reply[], key: { current: string | null } = { current: 'spki-1' }, supported = true) {
    const server = fakeServer(() => replies.shift() ?? { status: 200, body: { id: 'device-1' } });
    const signer: DeviceSigner = { supported, publicKey: async () => key.current, sign: async () => 'sig' };
    let uuids = 0;
    const subject = new SigningKeyRegistration(server.api, new DeviceIdentity(memoryStore({ 'device.id': 'device-1' }), () => 'x', 'ios'), signer, () => `k-${++uuids}`);
    const sentKeys = () => server.requests.map(({ body }) => (body as { signing_public_key?: string }).signing_public_key ?? null);

    return { subject, server, sentKeys, key };
  }

  it('klíč, který prošel, se před podpisem znovu neposílá', async () => {
    const { subject, sentKeys } = registration([]);

    expect(await subject.register()).toBe(true);
    expect(await subject.ensure()).toBe(true);
    expect(sentKeys()).toEqual(['spki-1']);
  });

  it.each<[string, Reply]>([
    ['výpadek sítě', 'network'],
    ['chyba serveru', { status: 503 }],
  ])('registrace, která neprošla (%s), se zkusí znovu před podpisem nebo po návratu do popředí', async (_case, failure) => {
    const { subject, server, sentKeys } = registration([failure]);

    expect(await subject.register()).toBe(false);
    expect(await subject.ensure()).toBe(true);
    expect(sentKeys()).toEqual(['spki-1', 'spki-1']);
    expect(server.requests[1]?.headers.get('Idempotency-Key')).not.toBe(server.requests[0]?.headers.get('Idempotency-Key'));
  });

  it('klíč, který při startu nevznikl (telefon bez kódu), se pošle, jakmile vznikne', async () => {
    const { subject, sentKeys, key } = registration([], { current: null });

    expect(await subject.register()).toBe(false);
    key.current = 'spki-po-kodu';
    expect(await subject.ensure()).toBe(true);
    expect(sentKeys()).toEqual([null, 'spki-po-kodu']);
  });

  it('souběžná volání sdílejí jeden požadavek', async () => {
    const { subject, server } = registration([]);

    expect(await Promise.all([subject.ensure(), subject.ensure(), subject.ensure()])).toEqual([true, true, true]);
    expect(server.requests).toHaveLength(1);
  });

  it('nová registrace (nové přihlášení) klíč znovu pošle', async () => {
    const { subject, sentKeys } = registration([]);
    await subject.register();
    await subject.register();

    expect(sentKeys()).toEqual(['spki-1', 'spki-1']);
  });

  it('telefon, který podepisovat neumí, se zaregistruje bez klíče a dál se neregistruje', async () => {
    const { subject, sentKeys } = registration([], { current: null }, false);

    expect(await subject.register()).toBe(true);
    expect(await subject.ensure()).toBe(true);
    expect(sentKeys()).toEqual([null]);
  });
});
