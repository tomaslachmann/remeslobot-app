import * as LocalAuthentication from 'expo-local-authentication';
import { Platform } from 'react-native';
import type { BiometricOutcome, Biometrics } from './BiometricLock';

/** Chyby, po kterých biometrika v telefonu nejde použít; ostatní (zrušení, nepoznaný obličej) jde zkusit znovu. */
const outcomeOfError: Partial<Record<LocalAuthentication.LocalAuthenticationError, BiometricOutcome>> = {
  not_enrolled: 'unavailable',
  not_available: 'unavailable',
  passcode_not_set: 'unavailable',
};

/**
 * `expo-local-authentication` (dokumentace SDK 58). Moje rozhodnutí (implementace): po
 * neúspěšných pokusech systém nabídne kód telefonu (`disableDeviceFallback` necháváme vypnuté),
 * aby řemeslník s rukavicemi nebo v masce nezůstal venku. Android je podle vize vždy „otisk“.
 */
export const expoBiometrics: Biometrics = {
  availableKind: async () => {
    const [hardware, enrolled] = await Promise.all([LocalAuthentication.hasHardwareAsync(), LocalAuthentication.isEnrolledAsync()]);
    if (!hardware || !enrolled) return null;
    const types = await LocalAuthentication.supportedAuthenticationTypesAsync();

    return Platform.OS === 'ios' && types.includes(LocalAuthentication.AuthenticationType.FACIAL_RECOGNITION) ? 'faceId' : 'fingerprint';
  },
  authenticate: async () => {
    const result = await LocalAuthentication.authenticateAsync({ promptMessage: 'Odemknout Remeslobot', cancelLabel: 'Zrušit', fallbackLabel: 'Použít kód' });

    return result.success ? 'success' : (outcomeOfError[result.error] ?? 'failed');
  },
};
