import { useRouter } from 'expo-router';
import { useState } from 'react';
import { Button } from '../../ui/controls/button/Button';
import { Screen } from '../../ui/screen/Screen';
import { ProviderButton } from '../providers/ProviderButton';
import { useAvailableProviders } from '../providers/useAvailableProviders';
import { useSignInLock } from './useSignInLock';

/**
 * Uvítání (návrh 14a): registrace telefonem, Apple, Google, nebo přihlášení vracejícího se
 * uživatele. Během přihlášení přes poskytovatele jsou ostatní způsoby neaktivní (`SignInLock`).
 */
export function WelcomeScreen() {
  const router = useRouter();
  const providers = useAvailableProviders();
  const [error, setError] = useState<string | null>(null);
  const { lock, running } = useSignInLock();
  const locked = running !== null;

  return (
    <Screen
      heading="display"
      title="Asistent, který za tebe vyřídí papíry."
      subtitle="Faktury, upomínky, zákazníci a telefon. Ty se věnuješ řemeslu."
      error={error}
      actions={
        <>
          <Button label="Začít s telefonem" disabled={locked} onPress={() => router.push({ pathname: '/phone', params: { purpose: 'register' } })} />
          {providers.map((method) => (
            <ProviderButton key={method.name} method={method} lock={lock} running={running} onError={setError} />
          ))}
          <Button label="Už mám účet" variant="link" disabled={locked} onPress={() => router.push({ pathname: '/phone', params: { purpose: 'signIn' } })} />
        </>
      }
    />
  );
}
