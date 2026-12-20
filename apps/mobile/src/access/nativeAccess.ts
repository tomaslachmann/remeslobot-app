import type { AccessKind, AccessOutcome } from './AccessKind';

/** Zjistí, jestli je v tomhle sestavení aplikace nativní modul Expo s daným jménem. */
export type NativeProbe = (nativeName: string) => boolean;

let installedProbe: NativeProbe = () => false;

/**
 * Nastaví, jak se zjišťují nativní moduly; volá se jednou při startu aplikace (`createServices`) s `requireOptionalNativeModule`
 * z Expo. Samotné Expo se tu nenačítá, protože se v testech nenačte (čeká React Native); bez nastavení nejsou druhy dostupné.
 */
export const installNativeProbe = (probe: NativeProbe) => {
  installedProbe = probe;
};

/**
 * Druh přístupu přes nativní modul Expo: `nativeName` je jméno modulu, které balíček hledá při načtení. Bez něj
 * (sestavení aplikace vzniklo dřív, než balíček přibyl) by import balíčku shodil aplikaci, proto se modul nejdřív zjistí
 * a balíček se načte až při žádosti (`request`). `isInstalled` je šev pro test.
 */
export function nativeAccess(
  nativeName: string,
  request: () => Promise<{ readonly granted: boolean }>,
  isInstalled: NativeProbe = (name) => installedProbe(name),
): AccessKind {
  return {
    available: () => isInstalled(nativeName),
    request: async (): Promise<AccessOutcome> => ((await request()).granted ? 'granted' : 'denied'),
  };
}
