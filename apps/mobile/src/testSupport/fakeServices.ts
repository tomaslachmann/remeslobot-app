import { apiRegistrationTexts } from '../consents/apiRegistrationTexts';
import type { Services } from '../services/createServices';
import type { fakeServer } from './fakeServer';
import { sha256Hex } from './sha256Hex';
import { signInDeps } from './signInDeps';

/**
 * Úplné služby aplikace nad falešným serverem pro test obrazovky (`provideServices`). Typ
 * `Services` bez přetypování: služba, která přibude a tady chybí, shodí typecheck.
 * UUID jsou `uuid-1`, `uuid-2`…
 */
export function fakeServices(handler: Parameters<typeof fakeServer>[0]) {
  const { server, store, deps } = signInDeps(handler);
  let uuids = 0;
  const services: Services = {
    ...deps,
    registrationTexts: apiRegistrationTexts(deps.api),
    newUuid: () => `uuid-${++uuids}`,
    sha256Hex,
  };

  return { server, store, services };
}
