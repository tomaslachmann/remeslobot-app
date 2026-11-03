import { useRouter } from 'expo-router';
import { useCallback, useState } from 'react';
import { useIdempotentWrite } from '../api/idempotency/useIdempotentWrite';
import { useServices } from '../services/ServicesContext';
import { submitSignIn } from '../signIn/submitSignIn';
import { Button } from '../ui/Button';
import { Checkbox } from '../ui/Checkbox';
import { Screen } from '../ui/Screen';
import { allAccepted, type ConsentName } from './RegistrationTexts';
import { useRegistrationTexts } from './useRegistrationTexts';

/**
 * Registrace nového uživatele: povinné souhlasy, na začátku nezaškrtnuté (#13, #163 A5, A6).
 * Bez všech zaškrtnutých se registrace neodešle. Texty dodá zdroj `registrationTexts` (šev #179).
 */
export function ConsentsScreen() {
  const router = useRouter();
  const services = useServices();
  const { texts, failed } = useRegistrationTexts();
  const [accepted, setAccepted] = useState<ReadonlySet<ConsentName>>(new Set());
  const [error, setError] = useState<string | null>(null);
  const action = useCallback(
    async (headers: Record<string, string>, consents: ConsentName[]) => {
      const pending = services.pending.get();
      if (pending === null) return null;

      return submitSignIn(services, pending.method, pending.credentials, consents, headers);
    },
    [services],
  );
  const { run, busy } = useIdempotentWrite(action);

  const toggle = (name: ConsentName) => {
    const next = new Set(accepted);
    if (!next.delete(name)) next.add(name);
    setAccepted(next);
  };

  const register = async () => {
    setError(null);
    const outcome = await run([...accepted]);
    // Údaje přihlášení se ztratily (restart aplikace): začne se znovu od uvítání.
    if (outcome === null) return router.replace('/welcome');
    if (outcome.status === 'rejected') setError(outcome.rejection.message);
  };

  if (texts === null) return <Screen title="" error={failed ? 'Texty souhlasů se nepodařilo načíst. Zkus to znovu.' : null} />;

  return (
    <Screen
      title={texts.title}
      error={error}
      actions={<Button label={texts.submit} onPress={() => void register()} disabled={!allAccepted(texts.consents, accepted)} busy={busy} />}
    >
      {texts.consents.map((field) => (
        <Checkbox key={field.name} label={field.label} checked={accepted.has(field.name)} onToggle={() => toggle(field.name)} />
      ))}
    </Screen>
  );
}
