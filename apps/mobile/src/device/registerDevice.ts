import type { ApiClient } from '@remeslobot/contracts';
import type { RequestKey } from '../api/idempotency/RequestKey';
import type { DeviceIdentity } from './DeviceIdentity';

/**
 * Zaregistruje zařízení přihlášeného uživatele s push tokenem (`PUT /devices/{device}`).
 * `null` = telefon token nemá (oznámení nechce nebo je nejde získat). Vrací, jestli se to povedlo.
 * `key` je idempotenční klíč téhle registrace (#414).
 */
export async function registerDevice(api: ApiClient, identity: DeviceIdentity, pushToken: string | null, key: RequestKey): Promise<boolean> {
  const device = await identity.current();
  const { response } = await api.PUT('/devices/{device}', {
    params: { path: { device: device.id }, header: key.headers() },
    body: { platform: device.platform, push_token: pushToken },
  });

  return response.ok;
}
