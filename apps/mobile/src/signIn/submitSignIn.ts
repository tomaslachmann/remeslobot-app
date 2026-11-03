import type { ApiClient } from '@remeslobot/contracts';
import { rejected, rejectionOf, type Rejected } from '../api/rejection';
import type { ConsentName } from '../consents/RegistrationTexts';
import type { DeviceIdentity } from '../device/DeviceIdentity';
import type { Session } from '../session/Session';
import type { PendingRegistration, SignInCredentials } from './SignInCredentials';

export type SignInOutcome = { status: 'signedIn' } | { status: 'consentsRequired' } | Rejected;

export type SignInDependencies = {
  api: ApiClient;
  device: DeviceIdentity;
  session: Session;
  pending: PendingRegistration;
};

/**
 * Přihlášení či registrace libovolným způsobem (`POST /auth/{method}`). Nový uživatel bez
 * souhlasů dostane `consents_required`: údaje počkají v paměti na obrazovku souhlasů.
 * Zařízení jiného uživatele (`device_taken`) dostane nové ID a přihlášení se zkusí jednou znovu
 * s novým idempotenčním klíčem (jiné tělo požadavku). Výpadek sítě vyhodí výjimku.
 */
export async function submitSignIn(
  deps: SignInDependencies,
  method: string,
  credentials: SignInCredentials,
  consents: ConsentName[] = [],
  headers: Record<string, string> = {},
): Promise<SignInOutcome> {
  const attempt = async (device: Awaited<ReturnType<DeviceIdentity['current']>>, attemptHeaders: Record<string, string>) =>
    deps.api.POST('/auth/{method}', {
      params: { path: { method } },
      body: { ...credentials, device, ...(consents.length > 0 ? { consents } : {}) },
      headers: attemptHeaders,
    });

  let result = await attempt(await deps.device.current(), headers);
  if (rejectionOf(result.error).code === 'device_taken') result = await attempt(await deps.device.renew(), {});

  if (result.data !== undefined) {
    deps.pending.clear();
    await deps.session.signedIn(result.data.token);

    return { status: 'signedIn' };
  }
  const rejection = rejectionOf(result.error);
  if (rejection.code === 'consents_required') {
    deps.pending.set({ method, credentials });

    return { status: 'consentsRequired' };
  }

  return rejected(rejection);
}
