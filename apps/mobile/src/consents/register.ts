import type { RequestKey } from '../api/idempotency/RequestKey';
import type { Rejected } from '../api/rejection';
import { submitSignIn, type SignInDependencies } from '../signIn/submitSignIn';
import type { Registration } from './RegistrationTexts';

/**
 * Výsledek odeslání obrazovky souhlasů. `restart`: údaje přihlášení se ztratily (restart
 * aplikace), začíná se od uvítání. `textsOutdated`: mezitím vyšlo nové znění souhlasů
 * (`consents_outdated`); obrazovka ukáže text serveru a načte znění znovu.
 */
export type RegisterOutcome = { status: 'signedIn' } | { status: 'restart' } | { status: 'textsOutdated'; message: string } | Rejected;

/** Registrace s přijatými souhlasy nad přihlášením, které na ně čeká. */
export async function register(deps: SignInDependencies, registration: Registration, key: RequestKey): Promise<RegisterOutcome> {
  const pending = deps.pending.get();
  if (pending === null) return { status: 'restart' };

  const outcome = await submitSignIn(deps, pending.method, pending.credentials, registration, key);

  return outcome.status === 'consentsRequired' ? { status: 'textsOutdated', message: outcome.message } : outcome;
}
