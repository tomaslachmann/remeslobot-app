import { requireOptionalNativeModule } from 'expo';

/**
 * Nativní modul podpisu zařízení (#276): iOS ve `ios/`, Android přijde v #1785. Kde modul není
 * (Android, Expo Go), je `null` a telefon podpis neumí. Kódy chyb popisuje `DeviceSigningModule.swift`.
 */
export type DeviceSigningModule = {
  /** Veřejný klíč P-256 jako base64 SubjectPublicKeyInfo (DER); klíč vznikne při prvním dotazu. */
  publicKey(): Promise<string>;
  /** Podpis bajtů UTF-8 zprávy (ECDSA se SHA-256, base64 DER); systém se zeptá na obličej nebo kód. */
  sign(message: string, reason: string): Promise<string>;
};

export const deviceSigningModule = requireOptionalNativeModule<DeviceSigningModule>('DeviceSigning');
