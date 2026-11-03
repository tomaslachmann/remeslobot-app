import { useCallback, useState } from 'react';
import { useIdempotentWrite } from '../api/idempotency/useIdempotentWrite';
import { useServices } from '../services/ServicesContext';
import { useSessionState } from '../session/useSession';
import { Button } from '../ui/Button';
import { Screen } from '../ui/Screen';

/**
 * Hlavní obrazovka kostry. Moje rozhodnutí (implementace): zatím jen kdo je přihlášený, jeho
 * firmy a odhlášení; rozhovor s parťákem a návrhy sem přinese #171.
 */
export function HomeScreen() {
  const { session } = useServices();
  const state = useSessionState();
  const [error, setError] = useState<string | null>(null);
  const action = useCallback(async (headers: Record<string, string>) => {
    await session.signOut(headers);

    return { status: 'signedOut' as const };
  }, [session]);
  const { run, busy } = useIdempotentWrite(action);

  if (state.status !== 'signedIn') return null;
  const { me } = state;

  const signOut = async () => {
    setError(null);
    const outcome = await run();
    if (outcome.status === 'rejected') setError('Odhlásit jde jen se signálem. Zkus to znovu.');
  };

  return (
    <Screen
      title={me.name ? `Ahoj, ${me.name}.` : 'Ahoj.'}
      subtitle={me.companies.map((company) => company.name).join(', ')}
      error={error}
      actions={<Button label="Odhlásit" variant="secondary" onPress={() => void signOut()} busy={busy} />}
    />
  );
}
