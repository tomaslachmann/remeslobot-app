import type { ApiClient } from '@remeslobot/contracts';
import { requireOptionalNativeModule } from 'expo';
import * as Crypto from 'expo-crypto';
import { Platform } from 'react-native';
import { phonePush } from '@/access/kinds/notifications/notificationsAccess';
import { installNativeProbe } from '@/access/nativeAccess';
import { apiBaseUrl } from '@/api/baseUrl';
import { createApi } from '@/api/createApi';
import { gatewayUrl } from '@/api/gatewayUrl';
import { uuidv7 } from '@/api/idempotency/uuidv7';
import { BiometricLock } from '@/biometrics/BiometricLock';
import { expoBiometrics } from '@/biometrics/expoBiometrics';
import { apiRegistrationTexts } from '@/consents/apiRegistrationTexts';
import type { RegistrationTextsSource } from '@/consents/RegistrationTexts';
import { nativeSpeech, type SpeechSource } from '@/conversation/speech/speechPlayer';
import { conversationSocket, type OpenConversationSocket, type SocketLike } from '@/conversation/stream/conversationSocket';
import { DeviceIdentity } from '@/device/DeviceIdentity';
import { PushToken } from '@/device/push/PushToken';
import { SigningKeyRegistration } from '@/device/SigningKeyRegistration';
import type { LinkSharer } from '@/documents/share/LinkSharer';
import type { ArchiveSharer } from '@/drawer/export/archive/ArchiveSharer';
import { nativeArchiveSharer } from '@/drawer/export/archive/nativeArchiveSharer';
import { nativeLinkSharer } from '@/documents/share/nativeLinkSharer';
import type { PhonePhotos } from '@/photos/PhonePhotos';
import { nativePhonePhotos } from '@/photos/nativePhonePhotos';
import { nativePdfViewer } from '@/documents/pdf/viewer/nativePdfViewer';
import type { PdfViewer } from '@/documents/pdf/viewer/PdfViewer';
import { Session } from '@/session/Session';
import type { DeviceSigner } from '@/signature/deviceSigner';
import { nativeDeviceSigner } from '@/signature/nativeDeviceSigner';
import { PendingRegistration } from '@/signIn/SignInCredentials';
import { secureStore } from '@/storage/secureStore';

/** Služby aplikace, vytvořené jednou při startu a předané obrazovkám přes kontext. */
export type Services = {
  api: ApiClient;
  session: Session;
  /** Odemykání obličejem nebo otiskem při otevření aplikace (#210). */
  biometricLock: BiometricLock;
  device: DeviceIdentity;
  /** Podpisový klíč zařízení pro souhlasy, které musí podepsat telefon (#276). */
  signer: DeviceSigner;
  /** Registrace veřejného podpisového klíče na serveru a jestli prošla (#276). */
  signingKey: SigningKeyRegistration;
  /** Push token telefonu pro registraci zařízení (#304). */
  pushToken: PushToken;
  pending: PendingRegistration;
  registrationTexts: RegistrationTextsSource;
  /** UUIDv7 z telefonu: idempotenční klíče a ID zařízení. */
  newUuid: () => string;
  sha256Hex: (value: string) => Promise<string>;
  /** Stream rozhovoru z gateway (#219). */
  openConversationSocket: OpenConversationSocket;
  /** Čtení odpovědí nahlas (#2446): služba `voice` a přehrávač telefonu. */
  speech: SpeechSource;
  /** Systémový náhled nebo sdílení PDF dokladu z dočasného souboru (#1508). */
  pdfViewer: PdfViewer;
  /** Fotoaparát a galerie telefonu (#325). */
  photos: PhonePhotos;
  /** Systémové sdílení odkazu do portálu u dokladu (#2038). */
  linkSharer: LinkSharer;
  /** Stažení a systémové sdílení archivu dat firmy (#1623). */
  archiveSharer: ArchiveSharer;
};

/**
 * Hlavičky bere třetím argumentem jen WebSocket z React Native. Globální typ je tu z knihovny DOM,
 * která třetí argument nezná, proto přetypování; chování je ověřené ve zdroji React Native 0.88.
 */
const openNativeSocket = (url: string, headers: { Authorization: string }) =>
  new (WebSocket as unknown as new (url: string, protocols: undefined, options: { headers: object }) => SocketLike)(url, undefined, { headers });

export function createServices(): Services {
  // Druhy přístupu z karty nabídky (#1635) zjišťují, jestli má sestavení aplikace nativní modul kalendáře, kontaktů a oznámení.
  installNativeProbe((name) => requireOptionalNativeModule(name) !== null);
  const newUuid = () => uuidv7(Date.now(), Crypto.getRandomBytes(10));
  let session: Session | undefined;
  const api = createApi({
    baseUrl: apiBaseUrl,
    token: () => session?.token() ?? null,
    onUnauthorized: () => session?.expire(),
    newIdempotencyKey: newUuid,
  });
  session = new Session(secureStore, api);

  const device = new DeviceIdentity(secureStore, newUuid, Platform.OS === 'android' ? 'android' : 'ios');
  const signer = nativeDeviceSigner();
  const pushToken = new PushToken(phonePush, secureStore);

  return {
    api,
    session,
    biometricLock: new BiometricLock(secureStore, expoBiometrics, session),
    device,
    signer,
    signingKey: new SigningKeyRegistration(api, device, signer, pushToken, newUuid),
    pushToken,
    pending: new PendingRegistration(),
    registrationTexts: apiRegistrationTexts(api),
    newUuid,
    sha256Hex: (value) => Crypto.digestStringAsync(Crypto.CryptoDigestAlgorithm.SHA256, value),
    openConversationSocket: conversationSocket({
      url: gatewayUrl,
      token: () => session?.token() ?? null,
      open: openNativeSocket,
    }),
    speech: nativeSpeech,
    pdfViewer: nativePdfViewer,
    photos: nativePhonePhotos,
    linkSharer: nativeLinkSharer,
    archiveSharer: nativeArchiveSharer,
  };
}
