/** Zabezpečené úložiště malých tajemství v telefonu (token, ID zařízení). */
export interface SecretStore {
  get(key: string): Promise<string | null>;
  set(key: string, value: string): Promise<void>;
  delete(key: string): Promise<void>;
}
