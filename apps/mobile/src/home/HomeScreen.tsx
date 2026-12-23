import { NoCompanyScreen } from '@/account/noCompany/NoCompanyScreen';
import { ContactsSyncRunner } from '@/contacts/sync/useContactsSync';
import { ConversationScreen } from '@/conversation/ConversationScreen';
import { useSessionState } from '@/session/useSession';

/**
 * Hlavní obrazovka je rozhovor s Bárou. Hooky rozhovoru se nesmí volat za `return`, proto
 * přihlášení řeší tenhle obal. Uživatel bez firmy dostane místo rozhovoru text a odhlášení (#315).
 * Vedle rozhovoru běží synchronizace kontaktů téže firmy (#238).
 */
export function HomeScreen() {
  const state = useSessionState();
  if (state.status !== 'signedIn') return null;
  const company = state.me.companies[0];
  if (!company) return <NoCompanyScreen />;

  return (
    <>
      <ContactsSyncRunner companyId={company.id} />
      <ConversationScreen userId={state.me.id} companyId={company.id} />
    </>
  );
}
