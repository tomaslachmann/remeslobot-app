import { useRouter } from 'expo-router';
import { useCallback, useState } from 'react';
import { StyleSheet, Text } from 'react-native';
import type { RequestKey } from '../api/idempotency/RequestKey';
import { useIdempotentWrite } from '../api/idempotency/useIdempotentWrite';
import { useServices } from '../services/ServicesContext';
import { submitSignIn } from '../signIn/submitSignIn';
import { Button } from '../ui/Button';
import { Checkbox } from '../ui/Checkbox';
import { Screen } from '../ui/Screen';
import { colors } from '../ui/theme';
import { registrationOf, type ConsentName, type Registration } from './RegistrationTexts';
import { useRegistrationTexts } from './useRegistrationTexts';

/**
 * Registrace nového uživatele: povinné souhlasy, na začátku nezaškrtnuté (#13, #163 A5, A6).
 * Bez všech zaškrtnutých se registrace neodešle; každý souhlas odejde s verzí a otiskem znění.
 */
export function ConsentsScreen() {
  const router = useRouter();
  const services = useServices();
  const { texts, failed } = useRegistrationTexts();
  const [accepted, setAccepted] = useState<ReadonlySet<ConsentName>>(new Set());
  const [error, setError] = useState<string | null>(null);
  const action = useCallback(
    async (key: RequestKey, registration: Registration) => {
      const pending = services.pending.get();
      if (pending === null) return null;

      return submitSignIn(services, pending.method, pending.credentials, registration, key);
    },
    [services],
  );
  const { run, busy } = useIdempotentWrite(action);

  if (texts === null) {
    // TODO(#179): dokud endpoint nedodá texty, registrace tady skončí touto hláškou.
    return <Screen title="Registraci teď nejde dokončit." error={failed ? 'Texty registrace se nepodařilo načíst. Zkus to později.' : null} />;
  }
  const registration = registrationOf(texts, accepted);

  const toggle = (name: ConsentName) => {
    const next = new Set(accepted);
    if (!next.delete(name)) next.add(name);
    setAccepted(next);
  };

  const register = async () => {
    if (registration === null) return;
    setError(null);
    const outcome = await run(registration);
    // Údaje přihlášení se ztratily (restart aplikace): začne se znovu od uvítání.
    if (outcome === null) return router.replace('/welcome');
    if (outcome.status === 'rejected') setError(outcome.rejection.message);
  };

  return (
    <Screen
      title={texts.title}
      error={error}
      actions={<Button label={texts.submit} onPress={() => void register()} disabled={registration === null} busy={busy} />}
    >
      {texts.consents.map((field) => (
        <Checkbox key={field.name} label={field.label} checked={accepted.has(field.name)} onToggle={() => toggle(field.name)} />
      ))}
      {/* TODO(#179): odkaz na Informace o zpracování údajů (dokument a jeho adresu dodá endpoint). */}
      <Text style={styles.notice}>{texts.privacyNotice}</Text>
    </Screen>
  );
}

const styles = StyleSheet.create({ notice: { fontSize: 15, color: colors.muted } });
