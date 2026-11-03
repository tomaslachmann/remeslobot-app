import type { ApiClient } from '@remeslobot/contracts';
import type { RequestKey } from '../api/idempotency/RequestKey';
import { rejected, rejectionOf, type Rejected } from '../api/rejection';
import type { Registration } from '../consents/RegistrationTexts';
import type { DeviceIdentity, DeviceInfo } from '../device/DeviceIdentity';
import type { Session } from '../session/Session';
import type { PendingRegistration, SignInCredentials } from './SignInCredentials';

/** `consentsRequired` nese text serveru: na obrazovce souhlasů vysvětlí, proč je potvrdit znovu. */
export type SignInOutcome = { status: 'signedIn' } | { status: 'consentsRequired'; message: string } | Rejected;

export type SignInDependencies = {
  api: ApiClient;
  device: DeviceIdentity;
  session: Session;
  pending: PendingRegistration;
};

/** Kódy, po kterých nový uživatel potřebuje (znovu) obrazovku souhlasů. */
const CONSENTS_NEEDED = new Set(['consents_required', 'consents_outdated']);

/**
 * Přihlášení či registrace libovolným způsobem (`POST /auth/{method}`) s klíčem ťuknutí.
 * Nový uživatel bez souhlasů dostane `consents_required`: údaje počkají v paměti na obrazovku
 * souhlasů. Zařízení jiného uživatele (`device_taken`) dostane nové ID a přihlášení se zkusí
 * jednou znovu s novým klíčem, protože tělo je jiné. Výpadek sítě vyhodí výjimku.
 */
export async function submitSignIn(
  deps: SignInDependencies,
  method: string,
  credentials: SignInCredentials,
  registration: Registration | null,
  key: RequestKey,
): Promise<SignInOutcome> {
  const attempt = (device: DeviceInfo, headers: Record<string, string>) =>
    deps.api.POST('/auth/{method}', {
      params: { path: { method } },
      body: { ...credentials, device, ...registration },
      headers,
    });

  let result = await attempt(await deps.device.current(), key.headers());
  if (rejectionOf(result.error).code === 'device_taken') result = await attempt(await deps.device.renew(), key.renew());

  if (result.data !== undefined) {
    deps.pending.clear();
    await deps.session.signedIn(result.data.token);

    return { status: 'signedIn' };
  }
  const rejection = rejectionOf(result.error);
  if (rejection.code !== null && CONSENTS_NEEDED.has(rejection.code)) {
    deps.pending.set({ method, credentials });

    return { status: 'consentsRequired', message: rejection.message };
  }

  return rejected(rejection);
}
