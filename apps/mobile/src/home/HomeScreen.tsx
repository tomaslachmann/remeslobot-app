import { ConversationScreen } from '../conversation/ConversationScreen';
import { useSessionState } from '../session/useSession';

/**
 * Hlavní obrazovka je rozhovor s Bárou. Hooky rozhovoru se nesmí volat za `return`, proto
 * přihlášení řeší tenhle obal. TODO(#315): odhlášení a dokumenty v přehledu účtu.
 */
export function HomeScreen() {
  const state = useSessionState();
  if (state.status !== 'signedIn') return null;
  const company = state.me.companies[0];
  if (!company) return null;

  return <ConversationScreen userId={state.me.id} companyId={company.id} />;
}
