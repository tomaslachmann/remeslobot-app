import type { ApiClient } from '@remeslobot/contracts';
import * as Crypto from 'expo-crypto';
import { Platform } from 'react-native';
import { apiBaseUrl } from '../api/baseUrl';
import { createApi } from '../api/createApi';
import { uuidv7 } from '../api/idempotency/uuidv7';
import { placeholderRegistrationTexts } from '../consents/placeholderRegistrationTexts';
import type { RegistrationTextsSource } from '../consents/RegistrationTexts';
import { DeviceIdentity } from '../device/DeviceIdentity';
import { Session } from '../session/Session';
import { PendingRegistration } from '../signIn/SignInCredentials';
import { secureStore } from '../storage/secureStore';

/** Služby aplikace, vytvořené jednou při startu a předané obrazovkám přes kontext. */
export type Services = {
  api: ApiClient;
  session: Session;
  device: DeviceIdentity;
  pending: PendingRegistration;
  registrationTexts: RegistrationTextsSource;
  newIdempotencyKey: () => string;
  sha256Hex: (value: string) => Promise<string>;
};

export function createServices(): Services {
  const newIdempotencyKey = () => uuidv7(Date.now(), Crypto.getRandomBytes(10));
  let session: Session | undefined;
  const api = createApi({
    baseUrl: apiBaseUrl,
    token: () => session?.token() ?? null,
    onUnauthorized: () => session?.expire(),
    newIdempotencyKey,
  });
  session = new Session(secureStore, api);

  return {
    api,
    session,
    device: new DeviceIdentity(secureStore, newIdempotencyKey, Platform.OS === 'android' ? 'android' : 'ios'),
    pending: new PendingRegistration(),
    registrationTexts: placeholderRegistrationTexts,
    newIdempotencyKey,
    sha256Hex: (value) => Crypto.digestStringAsync(Crypto.CryptoDigestAlgorithm.SHA256, value),
  };
}
