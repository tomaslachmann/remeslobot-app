import type { Middleware } from '@remeslobot/contracts';

/**
 * Připojí token zařízení (`Authorization: Bearer`). Když server token odmítne (401, vypršel po
 * nečinnosti nebo ho odhlásilo jiné zařízení), dá vědět sezení, aby ho aplikace zapomněla.
 */
export function authMiddleware(token: () => string | null, onUnauthorized: () => void): Middleware {
  return {
    onRequest({ request }) {
      const current = token();
      if (current === null) return undefined;
      request.headers.set('Authorization', `Bearer ${current}`);

      return request;
    },
    onResponse({ request, response }) {
      if (response.status === 401 && request.headers.has('Authorization')) onUnauthorized();

      return undefined;
    },
  };
}
