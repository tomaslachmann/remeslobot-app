import { rejected, rejectionOf, type Rejected } from '../../api/rejection';
import { submitSignIn, type SignInDependencies, type SignInOutcome } from '../submitSignIn';
import type { ProviderMethod } from './ProviderMethod';

export type ProviderSignInDependencies = SignInDependencies & { sha256Hex: (value: string) => Promise<string> };

export type ProviderSignInOutcome = SignInOutcome | { status: 'cancelled' };

/**
 * Společný tok pro Apple i Google (#13): jednorázový nonce ze serveru, poskytovateli jeho
 * SHA-256 v hex, serveru ID token se surovým nonce. Výpadek sítě vyhodí výjimku.
 */
export async function signInWithProvider(
  deps: ProviderSignInDependencies,
  method: ProviderMethod,
  headers: Record<string, string> = {},
): Promise<ProviderSignInOutcome> {
  const { data, error } = await deps.api.POST('/auth/nonce', { headers });
  if (data === undefined) return providerFailed(rejectionOf(error).message);

  let credential;
  try {
    credential = await method.requestIdToken(await deps.sha256Hex(data.nonce));
  } catch {
    return providerFailed('');
  }
  if (credential === null) return { status: 'cancelled' };

  return submitSignIn(deps, method.name, { id_token: credential.idToken, nonce: data.nonce, name: credential.name });
}

function providerFailed(serverMessage: string): Rejected {
  const message = serverMessage === '' ? 'Přihlášení se teď nepodařilo. Zkus to znovu, nebo použij telefon.' : serverMessage;

  return rejected({ code: null, message, retryAfter: null });
}
