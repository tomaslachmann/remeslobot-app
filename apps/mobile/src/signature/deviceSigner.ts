/**
 * Proč podpis v telefonu neproběhl: `cancelled` = uživatel zrušil dotaz na obličej nebo kód,
 * `unavailable` = klíč teď nejde vytvořit (telefon bez kódu), `missing` = klíč v telefonu není
 * (nevznikl, nebo ho systém smazal), `unsupported` = aplikace na tomhle systému podepisovat neumí
 * (Android do #1785), `failed` = cokoli jiného.
 */
export type SigningFailureCode = 'cancelled' | 'unavailable' | 'missing' | 'unsupported' | 'failed';

export class SigningFailure extends Error {
  constructor(readonly code: SigningFailureCode) {
    super(`Podpis v telefonu neproběhl: ${code}.`);
  }
}

/**
 * Podpisový klíč zařízení (#276, ADR 0038): soukromá část zůstává v telefonu, ven jde jen veřejný
 * klíč a podpisy. Algoritmus a tvary popisuje `packages/contracts/signatures/device-signature.json`.
 */
export type DeviceSigner = {
  /** Aplikace na tomhle systému podepisovat umí; `false` = podpis vždy skončí `unsupported`. TODO(#1785): Android. */
  readonly supported: boolean;
  /** Veřejný klíč jako base64 SubjectPublicKeyInfo (DER), nebo `null`, když telefon podpis neumí. */
  readonly publicKey: () => Promise<string | null>;
  /**
   * Podpis bajtů UTF-8 zprávy (ECDSA P-256 se SHA-256, base64 DER). Systém se předtím zeptá na
   * obličej nebo kód telefonu a ukáže `reason`. Neúspěch vyhodí {@link SigningFailure}.
   */
  readonly sign: (message: string, reason: string) => Promise<string>;
};
