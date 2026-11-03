import type { Middleware } from '@remeslobot/contracts';

/** Hlavička idempotenčního klíče; stejnou čte server (#170, rozhodnutí manažera k #32). */
export const IDEMPOTENCY_HEADER = 'Idempotency-Key';

/**
 * Každý požadavek nese idempotenční klíč z telefonu (definice hotovo, ADR 0043), bez fronty.
 * Klíč, který požadavku přidělil volající (opakování téže akce, {@link IdempotentWrite}), zůstává.
 */
export function idempotencyMiddleware(newKey: () => string): Middleware {
  return {
    onRequest({ request }) {
      if (request.headers.has(IDEMPOTENCY_HEADER)) return undefined;
      request.headers.set(IDEMPOTENCY_HEADER, newKey());

      return request;
    },
  };
}
