import type { components } from '@remeslobot/contracts';

type SignInRequest = components['schemas']['SignInRequest'];

/**
 * Údaje přihlášení z kontraktu: telefon a kód, nebo ID token a nonce. U nového uživatele
 * s telefonem k nim patří e-mail, který zadal ještě před souhlasy (#210).
 */
export type SignInCredentials = Omit<SignInRequest, 'device' | 'consents'>;

/** Přihlášení, které čeká na souhlasy nového uživatele (`consents_required`). */
export type PendingSignIn = { method: string; credentials: SignInCredentials };

/**
 * Přihlášení čekající na souhlasy, jen v paměti: kód z SMS i nonce na serveru platí dál
 * a obrazovka souhlasů pošle tytéž údaje znovu. Po restartu aplikace se začíná od začátku.
 */
export class PendingRegistration {
  private pending: PendingSignIn | null = null;

  set(pending: PendingSignIn): void {
    this.pending = pending;
  }

  get(): PendingSignIn | null {
    return this.pending;
  }

  clear(): void {
    this.pending = null;
  }
}
