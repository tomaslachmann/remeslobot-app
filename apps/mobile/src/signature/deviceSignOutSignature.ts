import { canonicalJson } from './canonicalJson';
import type { DeviceSigner } from './deviceSigner';

type SignedSignOut = {
  /** Přihlášený uživatel. */
  readonly userId: string;
  /** Odhlašované zařízení. */
  readonly deviceId: string;
  /** `signed_in_at` odhlašovaného zařízení přesně tak, jak ho vrátil seznam zařízení. */
  readonly signedInAt: string;
  /** Co systém ukáže u dotazu na obličej nebo kód. */
  readonly reason: string;
};

/**
 * Podepíše odhlášení jiného zařízení podle kontraktu serveru (`SignOutOtherDevice`, vektor
 * `packages/contracts/signatures/device-sign-out.json`): bajty UTF-8 kanonického JSON
 * `{action: "sign_out_device", device_id, signed_in_at, user_id}`, ID malými písmeny. Neúspěch podpisu
 * vyhodí `SigningFailure`.
 */
export const signDeviceSignOut = (signer: DeviceSigner, { userId, deviceId, signedInAt, reason }: SignedSignOut): Promise<string> =>
  signer.sign(canonicalJson({ action: 'sign_out_device', device_id: deviceId.toLowerCase(), signed_in_at: signedInAt, user_id: userId.toLowerCase() }), reason);
