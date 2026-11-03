import type { SessionState } from './Session';

export type NavigationGuards = { signedOut: boolean; unreachable: boolean; missingPhone: boolean; ready: boolean };

/**
 * Stav přihlášení → dostupné části aplikace. Při obnově po startu je vidět úvodní obrazovka
 * (pod splash screenem). Přihlášený uživatel bez telefonu (`missing` z `/me`, po Apple či Google)
 * musí telefon doplnit dřív, než se dostane dál (#13).
 */
export function navigationGuards(state: SessionState): NavigationGuards {
  const me = state.status === 'signedIn' ? state.me : null;
  const missingPhone = me !== null && me.missing.includes('phone');

  return {
    signedOut: state.status === 'signedOut' || state.status === 'restoring',
    unreachable: state.status === 'unreachable',
    missingPhone,
    ready: me !== null && !missingPhone,
  };
}
