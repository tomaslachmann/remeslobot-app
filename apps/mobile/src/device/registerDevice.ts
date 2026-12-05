import type { ApiClient } from '@remeslobot/contracts';
import type { RequestKey } from '@/api/idempotency/RequestKey';
import type { DeviceIdentity } from './DeviceIdentity';

/**
 * Zaregistruje zařízení přihlášeného uživatele s push tokenem (`PUT /devices/{device}`).
 * `null` = telefon token nemá (oznámení nechce nebo je nejde získat). Vrací, jestli se to povedlo.
 * `key` je idempotenční klíč téhle registrace (#414). `signingKey` je veřejný podpisový klíč
 * zařízení (#276, base64 SPKI); `null` = telefon podpis neumí a klíč se nemění. Server klíč zapíše
 * jednou a tentýž klíč znovu bere; jiný klíč odmítne (`signing_key_exists`) a registrace pak neprojde.
 * TODO(#1632): `signing_key_exists` řešit v Zařízeních v Účtu; zatím pomůže odhlásit a přihlásit se znovu
 * (odhlášení zařízení i s klíčem smaže).
 */
export async function registerDevice(api: ApiClient, identity: DeviceIdentity, pushToken: string | null, key: RequestKey, signingKey: string | null = null): Promise<boolean> {
  const device = await identity.current();
  const { response } = await api.PUT('/devices/{device}', {
    params: { path: { device: device.id }, header: key.headers() },
    body: { platform: device.platform, push_token: pushToken, ...(signingKey === null ? {} : { signing_public_key: signingKey }) },
  });

  return response.ok;
}
