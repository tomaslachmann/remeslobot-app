import { isRejection, type Rejection } from '@/api/rejection';
import type { ConfirmationMethod } from '@/biometrics/biometricTexts';
import type { BiometricLock } from '@/biometrics/BiometricLock';
import type { SigningKeyRegistration, SigningKeyState } from '@/device/SigningKeyRegistration';
import { SigningFailure, type DeviceSigner, type SigningFailureCode } from './deviceSigner';

/** Čím telefon podepisuje: klíč zařízení (#276), jeho registrace na serveru a SHA-256 ze služeb aplikace; `biometricLock` říká, čím se potvrzuje (texty). */
export type Signing = {
  readonly signer: DeviceSigner;
  readonly signingKey: Pick<SigningKeyRegistration, 'ensure'>;
  readonly sha256Hex: (value: string) => Promise<string>;
  readonly biometricLock: Pick<BiometricLock, 'confirmationMethod'>;
};

/** Kódy, pro které musí mít každá podepsaná akce text: neúspěch podpisu v telefonu a odmítnutí podpisu serverem. Nový kód nejde zapomenout. */
export type SigningFailureKey = SigningFailureCode | 'unregistered' | 'signing_key_exists' | 'signature_required' | 'rejected_signature';

/** Texty neúspěchů podpisu jedné akce: všechny povinné kódy a případně další (kódy akce). */
export type SigningFailureTexts = Readonly<Record<SigningFailureKey, string>> & Readonly<Record<string, string>>;

/** Klíč na serveru není (nebo je jiný): podpis by neprošel, tak se nic neposílá. Text doplní `readable` podle stavu. */
const notRegistered = (state: SigningKeyState): Rejection => ({ code: state, message: '', retryAfter: null });

/**
 * Neúspěch podpisu v telefonu nebo odmítnutí podpisu serverem jako `Rejection` se srozumitelným textem
 * z `failures` podle kódu. Kód zůstává, ostatní chyby projdou beze změny.
 */
function readable(error: unknown, failures: SigningFailureTexts): unknown {
  const code = error instanceof SigningFailure ? error.code : isRejection(error) ? error.code : null;
  const message = code !== null && Object.hasOwn(failures, code) ? failures[code] : undefined;
  if (code === null || message === undefined) return error;
  const rejection: Rejection = isRejection(error) ? { ...error, code, message } : { code, message, retryAfter: null };

  return rejection;
}

/**
 * Jedno pravidlo podpisu zařízení pro každou podepsanou akci (#1784, #1632): napřed se ověří registrace
 * klíče na serveru (a když neprošla, zkusí se znovu), pak `sign` podepíše to, co člověk viděl, a požadavek
 * `send` odejde s podpisem. Když klíč na serveru není a telefon ho má, skončí se před dotazem na obličej;
 * když ho telefon nemá, ohlásí to podpis (`missing`) a neregistrovaný klíč se ani pak neposílá. Zrušený dotaz
 * na obličej nic neodešle; neúspěch vyhodí `Rejection` s textem z `failures`.
 */
export async function signedAction<Signed, T>(signing: Signing, failures: (method: ConfirmationMethod) => SigningFailureTexts, sign: () => Promise<Signed>, send: (signed: Signed) => Promise<T>): Promise<T> {
  try {
    const state = await signing.signingKey.ensure();
    if (state !== 'registered' && (await signing.signer.publicKey()) !== null) throw notRegistered(state);
    const signed = await sign();
    if (state !== 'registered') throw notRegistered(state);

    return await send(signed);
  } catch (error) {
    throw readable(error, failures(signing.biometricLock.confirmationMethod()));
  }
}
