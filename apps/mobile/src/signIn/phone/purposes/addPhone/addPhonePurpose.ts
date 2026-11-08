import { rejected, rejectionOf } from '@/api/rejection';
import type { PhonePurpose } from '@/signIn/phone/purposes/PhonePurpose';

/** Doplnění telefonu přihlášenému uživateli (`POST /me/identities/phone`), typicky po Apple či Google. */
export const addPhonePurpose: PhonePurpose = {
  name: 'addPhone',
  phoneTitle: 'Na jaké číslo ti máme poslat kód?',
  phoneSubtitle: 'Telefon potřebujeme, protože přes něj asistent volá a píše zákazníkům.',
  async submit(deps, phone, code, key) {
    const { response, error } = await deps.api.POST('/me/identities/{method}', {
      params: { path: { method: 'phone' } },
      body: { phone, code },
      headers: key.headers(),
    });
    if (!response.ok) return rejected(rejectionOf(error));
    await deps.session.refresh();

    return { status: 'signedIn' };
  },
};
