import { useRouter } from 'expo-router';
import { useCallback, useState } from 'react';
import { useIdempotentWrite } from '../../api/idempotency/useIdempotentWrite';
import { useServices } from '../../services/ServicesContext';
import { Button } from '../../ui/Button';
import { Screen } from '../../ui/Screen';
import type { ProviderMethod } from '../providers/ProviderMethod';
import { signInWithProvider } from '../providers/signInWithProvider';
import { useAvailableProviders } from '../providers/useAvailableProviders';

/** Uvítání (návrh 14a): registrace telefonem, Apple, Google, nebo přihlášení vracejícího se uživatele. */
export function WelcomeScreen() {
  const router = useRouter();
  const services = useServices();
  const providers = useAvailableProviders();
  const [error, setError] = useState<string | null>(null);
  const action = useCallback(
    (headers: Record<string, string>, method: ProviderMethod) => signInWithProvider(services, method, headers),
    [services],
  );
  const { run, busy } = useIdempotentWrite(action);

  const continueWith = async (method: ProviderMethod) => {
    setError(null);
    const outcome = await run(method);
    if (outcome.status === 'rejected') setError(outcome.rejection.message);
    if (outcome.status === 'consentsRequired') router.push('/consents');
  };

  return (
    <Screen
      title="Asistent, který za tebe vyřídí papíry."
      subtitle="Faktury, upomínky, zákazníci a telefon. Ty se věnuješ řemeslu."
      error={error}
      actions={
        <>
          <Button label="Začít s telefonem" onPress={() => router.push({ pathname: '/phone', params: { purpose: 'register' } })} disabled={busy} />
          {providers.map((method) => (
            <Button key={method.name} label={method.label} variant="secondary" busy={busy} onPress={() => void continueWith(method)} />
          ))}
          <Button label="Už mám účet" variant="secondary" disabled={busy} onPress={() => router.push({ pathname: '/phone', params: { purpose: 'signIn' } })} />
        </>
      }
    />
  );
}
