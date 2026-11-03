import { useRouter } from 'expo-router';
import { useState } from 'react';
import { Button } from '../../ui/Button';
import { Screen } from '../../ui/Screen';
import { ProviderButton } from '../providers/ProviderButton';
import { useAvailableProviders } from '../providers/useAvailableProviders';

/** Uvítání (návrh 14a): registrace telefonem, Apple, Google, nebo přihlášení vracejícího se uživatele. */
export function WelcomeScreen() {
  const router = useRouter();
  const providers = useAvailableProviders();
  const [error, setError] = useState<string | null>(null);

  return (
    <Screen
      title="Asistent, který za tebe vyřídí papíry."
      subtitle="Faktury, upomínky, zákazníci a telefon. Ty se věnuješ řemeslu."
      error={error}
      actions={
        <>
          <Button label="Začít s telefonem" onPress={() => router.push({ pathname: '/phone', params: { purpose: 'register' } })} />
          {providers.map((method) => (
            <ProviderButton key={method.name} method={method} onError={setError} />
          ))}
          <Button label="Už mám účet" variant="secondary" onPress={() => router.push({ pathname: '/phone', params: { purpose: 'signIn' } })} />
        </>
      }
    />
  );
}
