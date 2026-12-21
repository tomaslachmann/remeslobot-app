import { Linking } from 'react-native';
import type { AccessKind, AccessOutcome } from './AccessKind';

/** Otevře nastavení tohohle telefonu pro aplikaci; když to systém odmítne, ťuknutí nic neudělá. */
export const openPhoneSettings = () => void Linking.openSettings().catch(() => undefined);

/**
 * Požádá systém o oprávnění (karta nabídky i Účet). Nativní chyba (modul nejde načíst, systém žádost shodí) se uživateli neukáže anglicky ani
 * surově: bere se jako odmítnutí (hlášení s odkazem do nastavení), surový text je jen v logu.
 */
export const requestOrDenied = async (kind: AccessKind): Promise<AccessOutcome> => {
  try {
    return await kind.request();
  } catch (error) {
    console.warn('Žádost o oprávnění selhala', error);
    return 'denied';
  }
};
