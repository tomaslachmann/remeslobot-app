import { IDEMPOTENCY_HEADER } from './idempotencyMiddleware';

/**
 * Idempotenční klíč jedné akce uživatele. `headers()` vrátí hlavičku s aktuálním klíčem,
 * `renew()` klíč vymění, když akce pokračuje požadavkem s jiným tělem (např. nové ID zařízení
 * po `device_taken`): tentýž klíč s jiným tělem by server odmítl.
 */
export interface RequestKey {
  headers(): Record<string, string>;
  renew(): Record<string, string>;
}

/** Klíč, který se mění jen na požádání; {@link IdempotentWrite} ho drží přes opakování. */
export function requestKey(newKey: () => string): RequestKey & { reset(): void } {
  let key = newKey();

  return {
    headers: () => ({ [IDEMPOTENCY_HEADER]: key }),
    renew: () => {
      key = newKey();

      return { [IDEMPOTENCY_HEADER]: key };
    },
    reset: () => {
      key = newKey();
    },
  };
}
