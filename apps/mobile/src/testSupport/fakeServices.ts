import type { ConversationStreamMessage } from '@remeslobot/contracts';
import { BiometricLock } from '@/biometrics/BiometricLock';
import { apiRegistrationTexts } from '@/consents/apiRegistrationTexts';
import type { ConversationListener } from '@/conversation/stream/conversationSocket';
import { PushToken } from '@/device/push/PushToken';
import { SigningKeyRegistration } from '@/device/SigningKeyRegistration';
import type { PhonePhotos } from '@/photos/PhonePhotos';
import type { Services } from '@/services/createServices';
import { SigningFailure, type DeviceSigner } from '@/signature/deviceSigner';
import type { fakeServer } from './fakeServer';
import { sha256Hex } from './sha256Hex';
import { signInDeps } from './signInDeps';

/** Telefon, který podepisovat neumí; test podpisu si podstrčí vlastní do `signing.current`. */
const noSigner: DeviceSigner = { supported: false, publicKey: async () => null, sign: async () => Promise.reject(new SigningFailure('unsupported')) };

/**
 * Úplné služby aplikace nad falešným serverem pro test obrazovky (`provideServices`). Typ
 * `Services` bez přetypování: služba, která přibude a tady chybí, shodí typecheck.
 * UUID jsou `uuid-1`, `uuid-2`…
 */
export function fakeServices(handler: Parameters<typeof fakeServer>[0], options?: Parameters<typeof fakeServer>[1]) {
  const { server, store, deps } = signInDeps(handler, options);
  let uuids = 0;
  const newUuid = () => `uuid-${++uuids}`;
  const socket = {
    companies: [] as string[],
    closed: 0,
    listener: null as ConversationListener | null,
    emit: (message: ConversationStreamMessage) => socket.listener?.onMessage(message),
    opened: () => socket.listener?.onOpen(),
    dropped: () => socket.listener?.onClose(),
  };
  const signing = { current: noSigner };
  /** Odkazy, které telefon nabídl ke sdílení; test selhání sdílení si podstrčí vlastní `share` do `links.share`. */
  const links = { shared: [] as string[], share: async (url: string) => void links.shared.push(url) };
  /** PDF, která telefon otevřel; test selhání náhledu si podstrčí vlastní `show` do `pdfs.show`. */
  const pdfs = { shown: [] as { fileName: string; bytes: Uint8Array }[], show: async (fileName: string, bytes: Uint8Array) => void pdfs.shown.push({ fileName, bytes }) };
  /** Fotoaparát a galerie; výchozí telefon fotit neumí, test fotek si podstrčí vlastní do `phonePhotos.current`. */
  const phonePhotos: { current: PhonePhotos } = {
    current: { available: () => false, get: async () => ({ status: 'cancelled' }), recover: async () => null, size: () => 0, read: async () => new Uint8Array() },
  };
  /** Archivy, které telefon stáhl a nabídl ke sdílení; test selhání si podstrčí vlastní `share` do `archives.share`. */
  const archives = { shared: [] as { url: string; headers: Record<string, string> }[], share: async (url: string, headers: Record<string, string>) => void archives.shared.push({ url, headers }), cleared: 0 };
  const signer: DeviceSigner = {
    get supported() {
      return signing.current.supported;
    },
    publicKey: () => signing.current.publicKey(),
    sign: (message, reason) => signing.current.sign(message, reason),
  };
  // Telefon bez povolených oznámení; test tokenu si podstrčí vlastní `PushToken`.
  const pushToken = new PushToken({ token: async () => null, onToken: () => () => undefined }, store);
  const services: Services = {
    ...deps,
    // Telefon bez biometriky; test odemykání si podstrčí vlastní `BiometricLock`.
    biometricLock: new BiometricLock(store, { availableKind: async () => null, authenticate: async () => 'unavailable' }, deps.session),
    registrationTexts: apiRegistrationTexts(deps.api),
    newUuid,
    sha256Hex,
    signer,
    signingKey: new SigningKeyRegistration(deps.api, deps.device, signer, pushToken, newUuid),
    pushToken,
    // Aplikace bez služby hlasu; test čtení nahlas si podstrčí vlastní `speech`.
    speech: { url: null, prepare: async () => Promise.reject(new Error('bez zvuku')) },
    pdfViewer: { show: (fileName, bytes) => pdfs.show(fileName, bytes) },
    photos: {
      available: () => phonePhotos.current.available(),
      get: (origin) => phonePhotos.current.get(origin),
      recover: () => phonePhotos.current.recover(),
      size: (photo) => phonePhotos.current.size(photo),
      read: (photo) => phonePhotos.current.read(photo),
    },
    linkSharer: { share: (url) => links.share(url) },
    archiveSharer: { share: (url, headers) => archives.share(url, headers), clear: () => void archives.cleared++ },
    openConversationSocket: (companyId, listener) => {
      socket.companies.push(companyId);
      socket.listener = listener;

      return () => {
        socket.closed++;
        socket.listener = null;
      };
    },
  };

  return { server, store, services, socket, signing, pdfs, links, archives, phonePhotos };
}
