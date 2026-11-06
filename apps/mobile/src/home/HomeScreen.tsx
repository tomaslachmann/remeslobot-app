import { ReadableDocumentLinks } from '../account/documents/ReadableDocumentLinks';
import { useSessionState } from '../session/useSession';
import { useSignOut } from '../session/useSignOut';
import { Button } from '../ui/controls/button/Button';
import { Screen } from '../ui/screen/Screen';

/**
 * Hlavní obrazovka kostry. Moje rozhodnutí (implementace): zatím jen kdo je přihlášený, jeho
 * firmy, odkazy na dokumenty k přečtení (#342) a odhlášení; rozhovor s parťákem a návrhy
 * sem přinese #171.
 */
export function HomeScreen() {
  const state = useSessionState();
  const { signOut, busy, error } = useSignOut();

  if (state.status !== 'signedIn') return null;
  const { me } = state;

  return (
    <Screen
      title={me.name ? `Ahoj, ${me.name}.` : 'Ahoj.'}
      subtitle={me.companies.map((company) => company.name).join(', ')}
      error={error}
      actions={
        <>
          {/* TODO(#315): přesunout do přehledu účtu */}
          <ReadableDocumentLinks />
          <Button label="Odhlásit" variant="secondary" onPress={() => void signOut()} busy={busy} />
        </>
      }
    />
  );
}
