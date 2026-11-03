import { useRouter } from 'expo-router';
import { useCallback, useRef } from 'react';
import type { RequestKey } from '../../api/idempotency/RequestKey';
import { useIdempotentWrite } from '../../api/idempotency/useIdempotentWrite';
import { useServices } from '../../services/ServicesContext';
import { Button } from '../../ui/Button';
import type { ProviderMethod } from './ProviderMethod';
import { signInWithProvider, type HeldCredentials } from './signInWithProvider';

type Props = { method: ProviderMethod; onError: (message: string | null) => void };

/**
 * Tlačítko jednoho poskytovatele. Každé má vlastní klíč ťuknutí a údaje k opakování, takže
 * opakování po výpadku nepomíchá Apple a Google.
 */
export function ProviderButton({ method, onError }: Props) {
  const router = useRouter();
  const services = useServices();
  const held = useRef<HeldCredentials>({ current: null });
  const action = useCallback((key: RequestKey) => signInWithProvider(services, method, key, held.current), [services, method]);
  const { run, busy } = useIdempotentWrite(action);

  const press = async () => {
    onError(null);
    const outcome = await run();
    if (outcome.status === 'rejected') onError(outcome.rejection.message);
    if (outcome.status === 'consentsRequired') router.push('/consents');
  };

  return <Button label={method.label} variant="secondary" busy={busy} onPress={() => void press()} />;
}
