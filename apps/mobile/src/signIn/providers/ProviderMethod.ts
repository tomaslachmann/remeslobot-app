import type { ComponentType } from 'react';

/**
 * ID token od poskytovatele; jméno posílá jen Apple a jen při prvním přihlášení. Jednorázový kód
 * posílá taky jen Apple: server si díky němu může při výmazu účtu přihlášení u Applu zrušit (#1627).
 */
export type ProviderCredential = { idToken: string; name: string | null; authorizationCode?: string | null };

/** Stav tlačítka poskytovatele: stisk, „pracuju“ a vypnuté (běží jiný způsob přihlášení). */
export type ProviderButtonProps = { onPress: () => void; busy: boolean; disabled: boolean };

/**
 * Způsob přihlášení přes poskytovatele (Apple, Google). Nový poskytovatel = nový modul
 * v podsložce a registrace v `providerMethods`; tok přihlášení se podle druhu nevětví.
 */
export interface ProviderMethod {
  /** Jméno způsobu v API (`POST /auth/{method}`). */
  readonly name: string;
  /**
   * Tlačítko na uvítací obrazovce podle pravidel značky poskytovatele (logo, barvy, text).
   * Každý poskytovatel kreslí svoje, tok přihlášení se podle druhu nevětví.
   */
  readonly SignInButton: ComponentType<ProviderButtonProps>;
  isAvailable(): Promise<boolean>;
  /**
   * Přihlášení u poskytovatele s otiskem nonce (SHA-256 v hex), který poskytovatel vloží do
   * ID tokenu. `null` = uživatel přihlášení zrušil.
   */
  requestIdToken(hashedNonce: string): Promise<ProviderCredential | null>;
}
