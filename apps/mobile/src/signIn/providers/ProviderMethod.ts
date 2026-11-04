import type { IconName } from '../../ui/icon/icons';

/** ID token od poskytovatele; jméno posílá jen Apple a jen při prvním přihlášení. */
export type ProviderCredential = { idToken: string; name: string | null };

/**
 * Způsob přihlášení přes poskytovatele (Apple, Google). Nový poskytovatel = nový modul
 * v podsložce a registrace v `providerMethods`; tok přihlášení se podle druhu nevětví.
 */
export interface ProviderMethod {
  /** Jméno způsobu v API (`POST /auth/{method}`). */
  readonly name: string;
  /** Text tlačítka na uvítací obrazovce. */
  readonly label: string;
  /** Logo poskytovatele vlevo od textu tlačítka. */
  readonly icon: IconName;
  isAvailable(): Promise<boolean>;
  /**
   * Přihlášení u poskytovatele s otiskem nonce (SHA-256 v hex), který poskytovatel vloží do
   * ID tokenu. `null` = uživatel přihlášení zrušil.
   */
  requestIdToken(hashedNonce: string): Promise<ProviderCredential | null>;
}
