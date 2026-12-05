import { deviceSigningModule, type DeviceSigningModule } from '../../modules/device-signing';
import { SigningFailure, type DeviceSigner, type SigningFailureCode } from './deviceSigner';

/** Kódy chyb nativního modulu (`DeviceSigningModule.swift`); neznámý kód je `failed`. */
const failureCodes = new Map<unknown, SigningFailureCode>([
  ['ERR_SIGNING_CANCELLED', 'cancelled'],
  ['ERR_SIGNING_UNAVAILABLE', 'unavailable'],
  ['ERR_SIGNING_KEY_MISSING', 'missing'],
]);

const failureOf = (error: unknown) =>
  new SigningFailure(failureCodes.get(typeof error === 'object' && error !== null && 'code' in error ? error.code : undefined) ?? 'failed');

/**
 * Podpis přes nativní modul. Bez modulu (Android do #1785) telefon podpis neumí: veřejný klíč je
 * `null` a podpis vyhodí `unsupported`. Selhání veřejného klíče (třeba telefon bez kódu) je taky `null`:
 * zařízení se zaregistruje bez klíče a `SigningKeyRegistration` to zkusí znovu.
 */
export function nativeDeviceSigner(module: DeviceSigningModule | null = deviceSigningModule): DeviceSigner {
  return {
    supported: module !== null,
    publicKey: async () => (module === null ? null : module.publicKey().catch(() => null)),
    sign: async (message, reason) => {
      if (module === null) throw new SigningFailure('unsupported');
      try {
        return await module.sign(message, reason);
      } catch (error) {
        throw failureOf(error);
      }
    },
  };
}
