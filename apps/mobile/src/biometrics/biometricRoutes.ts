import type { NavigationGuards } from '@/session/navigationGuards';
import type { BiometricGate } from './BiometricLock';

export type BiometricRoutes = NavigationGuards & { biometricOffer: boolean; biometricUnlock: boolean };

const closedRoutes: BiometricRoutes = { signedOut: false, unreachable: false, missingPhone: false, ready: false, biometricOffer: false, biometricUnlock: false };

/** Pod splash screenem zůstává `(auth)` jako při obnově sezení: skupina bez dat a bez registrace zařízení. */
const gatedRoutes: Record<Exclude<BiometricGate, 'open'>, BiometricRoutes> = {
  checking: { ...closedRoutes, signedOut: true },
  offer: { ...closedRoutes, biometricOffer: true },
  locked: { ...closedRoutes, biometricUnlock: true },
};

/** Zavřená brána schová všechny části aplikace; otevřená nechá trasy podle stavu přihlášení. */
export function biometricRoutes(guards: NavigationGuards, gate: BiometricGate): BiometricRoutes {
  return gate === 'open' ? { ...closedRoutes, ...guards } : gatedRoutes[gate];
}
