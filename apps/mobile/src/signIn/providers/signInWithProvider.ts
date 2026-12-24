import type { RequestKey } from '@/api/idempotency/RequestKey';
import { rejected, rejectionOf, type Rejected } from '@/api/rejection';
import type { SignInCredentials } from '@/signIn/SignInCredentials';
import { submitSignIn, type SignInDependencies, type SignInOutcome } from '@/signIn/submitSignIn';
import type { ProviderMethod } from './ProviderMethod';

export type ProviderSignInDependencies = SignInDependencies & { sha256Hex: (value: string) => Promise<string> };

export type ProviderSignInOutcome = SignInOutcome | { status: 'cancelled' };

/**
 * Údaje od poskytovatele, které čekají na opakování po výpadku sítě: další ťuknutí pošle
 * tentýž ID token a nonce se stejným klíčem, takže server akci neprovede dvakrát.
 */
export type HeldCredentials = { current: SignInCredentials | null };

/**
 * Společný tok pro Apple i Google (#13): jednorázový nonce ze serveru (s vlastním klíčem),
 * poskytovateli jeho SHA-256 v hex, serveru ID token se surovým nonce a klíčem ťuknutí.
 * Výpadek sítě vyhodí výjimku; údaje pak zůstanou v `held` pro další ťuknutí.
 */
export async function signInWithProvider(
  deps: ProviderSignInDependencies,
  method: ProviderMethod,
  key: RequestKey,
  held: HeldCredentials,
): Promise<ProviderSignInOutcome> {
  if (held.current === null) {
    const { data, error } = await deps.api.POST('/auth/nonce');
    if (data === undefined) return providerFailed(rejectionOf(error).message);

    let credential;
    try {
      credential = await method.requestIdToken(await deps.sha256Hex(data.nonce));
    } catch {
      return providerFailed('');
    }
    if (credential === null) return { status: 'cancelled' };
    held.current = {
      id_token: credential.idToken,
      nonce: data.nonce,
      name: credential.name,
      ...(credential.authorizationCode ? { authorization_code: credential.authorizationCode } : {}),
    };
  }

  const outcome = await submitSignIn(deps, method.name, held.current, null, key);
  held.current = null;

  return outcome;
}

function providerFailed(serverMessage: string): Rejected {
  const message = serverMessage === '' ? 'Přihlášení se teď nepodařilo. Zkus to znovu, nebo použij telefon.' : serverMessage;

  return rejected({ code: null, message, retryAfter: null });
}
