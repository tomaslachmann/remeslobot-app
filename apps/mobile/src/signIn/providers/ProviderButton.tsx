import { useRouter } from 'expo-router';
import { useCallback, useRef } from 'react';
import type { RequestKey } from '../../api/idempotency/RequestKey';
import { useIdempotentWrite } from '../../api/idempotency/useIdempotentWrite';
import { useServices } from '../../services/ServicesContext';
import { Button } from '../../ui/controls/button/Button';
import type { SignInCredentials } from '../SignInCredentials';
import type { SignInLock } from '../welcome/SignInLock';
import type { ProviderMethod } from './ProviderMethod';
import { signInWithProvider } from './signInWithProvider';

type Props = { method: ProviderMethod; lock: SignInLock; running: string | null; onError: (message: string | null) => void };

/**
 * Tlačítko jednoho poskytovatele. Každé má vlastní klíč ťuknutí a údaje k opakování, takže
 * opakování po výpadku nepomíchá Apple a Google. Kdo právě běží, určuje zámek obrazovky.
 */
export function ProviderButton({ method, lock, running, onError }: Props) {
  const router = useRouter();
  const services = useServices();
  const held = useRef<SignInCredentials | null>(null);
  const action = useCallback((key: RequestKey) => signInWithProvider(services, method, key, held), [services, method]);
  const { run } = useIdempotentWrite(action);

  const press = async () => {
    onError(null);
    const outcome = await lock.run(method.name, run);
    if (outcome === null) return;
    if (outcome.status === 'rejected') onError(outcome.rejection.message);
    if (outcome.status === 'consentsRequired') router.push('/consents');
  };

  const busy = running === method.name;

  return (
    <Button
      label={method.label}
      icon={method.icon}
      variant="outline"
      busy={busy}
      disabled={running !== null && !busy}
      onPress={() => void press()}
    />
  );
}
