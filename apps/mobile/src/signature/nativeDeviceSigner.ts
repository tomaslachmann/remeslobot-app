import { deviceSigningModule, type DeviceSigningModule } from '../../modules/device-signing';
import { SigningFailure, type DeviceSigner, type SigningFailureCode } from './deviceSigner';

/** Kódy chyb nativního modulu (`DeviceSigningModule.swift`). Chybějící klíč je pro uživatele obecné selhání. */
const failureCodes = new Map<unknown, SigningFailureCode>([
  ['ERR_SIGNING_CANCELLED', 'cancelled'],
  ['ERR_SIGNING_UNAVAILABLE', 'unavailable'],
]);

const failureOf = (error: unknown) =>
  new SigningFailure(failureCodes.get(typeof error === 'object' && error !== null && 'code' in error ? error.code : undefined) ?? 'failed');

/**
 * Podpis přes nativní modul. Bez modulu (Android do #1785) telefon podpis neumí: veřejný klíč je
 * `null` a podpis vyhodí `unavailable`. Selhání veřejného klíče (třeba telefon bez kódu) je taky `null`:
 * zařízení se zaregistruje bez klíče a podpis se ozve sám.
 */
export function nativeDeviceSigner(module: DeviceSigningModule | null = deviceSigningModule): DeviceSigner {
  return {
    publicKey: async () => (module === null ? null : module.publicKey().catch(() => null)),
    sign: async (message, reason) => {
      if (module === null) throw new SigningFailure('unavailable');
      try {
        return await module.sign(message, reason);
      } catch (error) {
        throw failureOf(error);
      }
    },
  };
}
