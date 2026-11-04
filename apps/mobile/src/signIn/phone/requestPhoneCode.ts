import type { ApiClient } from '@remeslobot/contracts';
import type { RequestKey } from '../../api/idempotency/RequestKey';
import { rejected, rejectionOf, type Rejected, type Rejection } from '../../api/rejection';

/** Odeslaný kód: za kolik sekund jde poslat znovu a kolik má číslic (délku zná jen server, #438). */
export type SentPhoneCode = { resendAfter: number; codeLength: number };

export type PhoneCodeSent = { status: 'sent' } & SentPhoneCode;

/**
 * Server odmítl číslo samo (422: neplatný vstup `phone`, `invalid_phone`, `unsupported_phone`).
 * Jiné odmítnutí (429 moc pokusů, 409, porucha serveru) se čísla netýká.
 */
export type InvalidPhone = { status: 'invalidPhone'; rejection: Rejection };

/** U tohohle požadavku vrací 422 jen chyba čísla: jiné pole požadavek nemá (`PhoneRequest`). */
const invalidPhoneStatus = 422;

/**
 * Pošle kód z SMS (`POST /auth/phone/code`) pro přihlášení i doplnění telefonu. Číslo posílá,
 * jak ho uživatel napsal; tvar čísla posoudí server. Výpadek sítě vyhodí výjimku.
 */
export async function requestPhoneCode(api: ApiClient, phone: string, key: RequestKey): Promise<PhoneCodeSent | InvalidPhone | Rejected> {
  const { data, error, response } = await api.POST('/auth/phone/code', { body: { phone }, headers: key.headers() });
  if (data !== undefined) return { status: 'sent', resendAfter: data.resend_after, codeLength: data.code_length };

  const rejection = rejectionOf(error);

  return response.status === invalidPhoneStatus ? { status: 'invalidPhone', rejection } : rejected(rejection);
}
