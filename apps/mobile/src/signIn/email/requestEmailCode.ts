import type { ApiClient } from '@remeslobot/contracts';
import type { RequestKey } from '@/api/idempotency/RequestKey';
import { rejected, rejectionOf, type Rejected } from '@/api/rejection';
import type { SentCode } from '@/signIn/code/CodeStep';

export type EmailCodeSent = { status: 'sent'; expiresIn: number } & SentCode;

/**
 * Pošle kód k ověření e-mailu (`POST /auth/email/code`). Server odpovídá stejně jako u kódu z SMS
 * (odstup, počet číslic). Výpadek sítě vyhodí výjimku.
 */
export async function requestEmailCode(api: ApiClient, email: string, key: RequestKey): Promise<EmailCodeSent | Rejected> {
  const { data, error } = await api.POST('/auth/email/code', { body: { email }, headers: key.headers() });

  return data === undefined ? rejected(rejectionOf(error)) : { status: 'sent', resendAfter: data.resend_after, codeLength: data.code_length, expiresIn: data.expires_in };
}

/** Ověří kód z e-mailu (`POST /auth/email/confirm`) a vrátí jednorázový doklad pro registraci. */
export async function confirmEmailCode(api: ApiClient, email: string, code: string, key: RequestKey): Promise<{ status: 'verified'; proof: string } | Rejected> {
  const { data, error } = await api.POST('/auth/email/confirm', { body: { email, code }, headers: key.headers() });

  return data === undefined ? rejected(rejectionOf(error)) : { status: 'verified', proof: data.email_proof };
}
