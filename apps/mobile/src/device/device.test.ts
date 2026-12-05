import { describe, expect, it } from 'vitest';
import { requestKey } from '@/api/idempotency/RequestKey';
import { fakeServer, memoryStore } from '@/testSupport/fakeServer';
import { DeviceIdentity } from './DeviceIdentity';
import { registerDevice } from './registerDevice';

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
