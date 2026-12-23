import { useQuery } from '@tanstack/react-query';
import { Text } from 'react-native';
import { contactsAccess, phoneContacts } from '@/access/kinds/contacts/contactsAccess';
import { useAccessGrants } from '@/account/accessGrants/useAccessGrants';
import { accountKey } from '@/account/overview/useAccountOverview';
import { useSessionState } from '@/session/useSession';
import { colors, textColorStyle, typography } from '@/ui/theme';

type Props = { readonly phone: string; readonly companyId: string };

/**
 * Jméno, pod kterým má řemeslník číslo `phone` v kontaktech telefonu (#238, zakladatel 23. 12. 2026: „Ano, jméno doplní
 * telefon (Doporučeno)“). Server jména nezná a nedostane ho ani teď: čte se v telefonu a jen se ukáže. Vypnutý přístup ke
 * kontaktům platí i tady. Bez jména (chybí oprávnění, kontakt nebo jméno) se neukáže nic a karta stojí na čísle.
 */
export function PhoneContactName({ phone, companyId }: Props) {
  const session = useSessionState();
  const granted = useAccessGrants(companyId).grants?.some(({ kind, state }) => kind === 'contacts' && state === 'granted') === true;
  const { data: name } = useQuery({
    // Pod klíčem Účtu: po odhlášení se zapomene.
    queryKey: [...accountKey(session.status === 'signedIn' ? session.me.id : null, companyId), 'phone-contact-name', phone],
    // Text nativní chyby může nést údaje z kontaktů, do logu proto nejde; karta zůstane bez jména.
    queryFn: () => phoneContacts.nameOf(phone).catch(() => null),
    enabled: granted && contactsAccess.available(),
  });

  return granted && name ? <Text style={{ ...typography.body, ...textColorStyle(colors.text.ink) }}>{name}</Text> : null;
}
