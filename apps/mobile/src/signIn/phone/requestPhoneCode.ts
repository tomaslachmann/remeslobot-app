import type { ApiClient } from '@remeslobot/contracts';
import { rejected, rejectionOf, type Rejected } from '../../api/rejection';

export type PhoneCodeSent = { status: 'sent'; resendAfter: number };

/**
 * Pošle kód z SMS (`POST /auth/phone/code`) pro přihlášení i doplnění telefonu. Číslo posílá,
 * jak ho uživatel napsal; tvar čísla posoudí server. Výpadek sítě vyhodí výjimku.
 */
export async function requestPhoneCode(api: ApiClient, phone: string, headers: Record<string, string> = {}): Promise<PhoneCodeSent | Rejected> {
  const { data, error } = await api.POST('/auth/phone/code', { body: { phone }, headers });
  if (data === undefined) return rejected(rejectionOf(error));

  return { status: 'sent', resendAfter: data.resend_after };
}
