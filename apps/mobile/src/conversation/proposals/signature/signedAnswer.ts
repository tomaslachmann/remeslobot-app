import { isRejection, type Rejection } from '@/api/rejection';
import type { OpenProposal } from '@/conversation/proposals/proposalModule';
import { proposalTexts } from '@/conversation/proposals/proposalTexts';
import type { SigningKeyRegistration, SigningKeyState } from '@/device/SigningKeyRegistration';
import { SigningFailure, type DeviceSigner } from '@/signature/deviceSigner';
import { signProposalAnswer, type SignedAnswer } from '@/signature/proposalSignature';

const texts = proposalTexts.signature;

/** Čím telefon podepisuje: klíč zařízení (#276), jeho registrace na serveru a SHA-256 ze služeb aplikace. */
export type Signing = {
  readonly signer: DeviceSigner;
  readonly signingKey: Pick<SigningKeyRegistration, 'ensure'>;
  readonly sha256Hex: (value: string) => Promise<string>;
};

/** Klíč na serveru není (nebo je jiný): podpis by neprošel, tak se nic neposílá. Text doplní `readable` podle stavu. */
const notRegistered = (state: SigningKeyState): Rejection => ({ code: state, message: '', retryAfter: null });

/**
 * Neúspěch podpisu v telefonu nebo odmítnutí podpisu serverem jako `Rejection` se srozumitelným textem.
 * Kód zůstává, ostatní chyby projdou beze změny.
 */
function readable(error: unknown): unknown {
  const code = error instanceof SigningFailure ? error.code : isRejection(error) ? error.code : null;
  const message = code !== null && Object.hasOwn(texts.failures, code) ? texts.failures[code] : undefined;
  if (code === null || message === undefined) return error;
  const rejection: Rejection = isRejection(error) ? { ...error, code, message } : { code, message, retryAfter: null };

  return rejection;
}

/**
 * Podepsaná odpověď na návrh (#1784): napřed se ověří registrace klíče na serveru (a když neprošla,
 * zkusí se znovu), pak podpis obsahu, který karta ukázala (`payload` z výpisu), a požadavek `send`
 * s otiskem a podpisem. Když klíč na serveru není a telefon ho má, skončí se před dotazem na obličej;
 * když ho telefon nemá, ohlásí to podpis (`missing`) a neregistrovaný klíč se ani pak neposílá. Zrušený dotaz na obličej nic neodešle; neúspěch vyhodí
 * `Rejection` s textem pro řemeslníka.
 */
export async function signedAnswer<T>(signing: Signing, companyId: string, proposal: OpenProposal, answer: unknown, send: (signed: SignedAnswer) => Promise<T>): Promise<T> {
  try {
    const state = await signing.signingKey.ensure();
    if (state !== 'registered' && (await signing.signer.publicKey()) !== null) throw notRegistered(state);
    const signed = await signProposalAnswer(signing.signer, signing.sha256Hex, { companyId, proposalId: proposal.id, payload: proposal.payload, answer, reason: texts.reason });
    if (state !== 'registered') throw notRegistered(state);

    return await send(signed);
  } catch (error) {
    throw readable(error);
  }
}
