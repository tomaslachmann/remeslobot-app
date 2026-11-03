import type { Middleware } from '@remeslobot/contracts';

/**
 * Moje rozhodnutí (implementace): jméno hlavičky podle návrhu IETF „Idempotency-Key“. Serverovou
 * stranu dodá #170 a musí číst stejnou hlavičku.
 */
export const IDEMPOTENCY_HEADER = 'Idempotency-Key';

/** Moje rozhodnutí (implementace): klíč nesou zápisy; čtení jsou idempotentní sama. */
const WRITE_METHODS = new Set(['POST', 'PUT', 'PATCH', 'DELETE']);

/**
 * Každý zápis nese idempotenční klíč z telefonu (ADR 0043), bez fronty. Klíč, který požadavku
 * přidělil volající (opakování téže akce, {@link IdempotentWrite}), zůstává.
 */
export function idempotencyMiddleware(newKey: () => string): Middleware {
  return {
    onRequest({ request }) {
      if (!WRITE_METHODS.has(request.method.toUpperCase()) || request.headers.has(IDEMPOTENCY_HEADER)) return undefined;
      request.headers.set(IDEMPOTENCY_HEADER, newKey());

      return request;
    },
  };
}
