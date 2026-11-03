import { useRouter } from 'expo-router';
import { useCallback, useState } from 'react';
import { StyleSheet, Text } from 'react-native';
import type { RequestKey } from '../api/idempotency/RequestKey';
import { useIdempotentWrite } from '../api/idempotency/useIdempotentWrite';
import { useServices } from '../services/ServicesContext';
import { Button } from '../ui/Button';
import { Checkbox } from '../ui/Checkbox';
import { Loading } from '../ui/Loading';
import { Screen } from '../ui/Screen';
import { colors } from '../ui/theme';
import { register } from './register';
import { registrationOf, type ConsentName, type Registration } from './RegistrationTexts';
import { useRegistrationTexts } from './useRegistrationTexts';

/**
 * Registrace nového uživatele: povinné souhlasy, na začátku nezaškrtnuté (#13, #163 A5, A6).
 * Texty jsou z `GET /legal-documents` (prostý text, zalomení řádků zůstávají). Bez všech
 * zaškrtnutých se registrace neodešle; každý souhlas odejde s verzí a otiskem znění.
 */
export function ConsentsScreen() {
  const router = useRouter();
  const services = useServices();
  const { state, reload } = useRegistrationTexts();
  const [accepted, setAccepted] = useState<ReadonlySet<ConsentName>>(new Set());
  const [error, setError] = useState<string | null>(null);
  const action = useCallback((key: RequestKey, registration: Registration) => register(services, registration, key), [services]);
  const { run, busy } = useIdempotentWrite(action);

  if (state.status === 'failed') {
    return (
      <Screen
        title="Registraci teď nejde dokončit."
        error="Texty registrace se nepodařilo načíst. Zkus to znovu."
        actions={<Button label="Zkusit znovu" onPress={reload} />}
      />
    );
  }
  if (state.texts === null) return <Loading />;
  const { texts } = state;
  // Nové znění se načítá: staré texty zůstanou vidět, ale nejde je potvrdit.
  const reloading = state.status === 'loading';
  const registration = registrationOf(texts, accepted);

  const toggle = (name: ConsentName) => {
    const next = new Set(accepted);
    if (!next.delete(name)) next.add(name);
    setAccepted(next);
  };

  const submit = async () => {
    if (registration === null) return;
    setError(null);
    const outcome = await run(registration);
    if (outcome.status === 'restart') return router.replace('/(auth)');
    if (outcome.status === 'rejected') setError(outcome.rejection.message);
    if (outcome.status === 'textsOutdated') {
      // Nové znění: souhlasy se potvrzují znovu nad čerstvě načtenými texty.
      setError(outcome.message);
      setAccepted(new Set());
      reload();
    }
  };

  return (
    <Screen
      title={texts.title}
      subtitle={texts.explanation}
      error={error}
      actions={<Button label={texts.submit} onPress={() => void submit()} disabled={registration === null || reloading} busy={busy} />}
    >
      {texts.consents.map((field) => (
        <Checkbox key={field.name} label={field.label} checked={accepted.has(field.name)} disabled={reloading} onToggle={() => toggle(field.name)} />
      ))}
      <Text style={styles.notice}>{texts.note}</Text>
      {/* TODO(#178): pod textem samostatný odkaz „Zásady ochrany osobních údajů“, který otevře
          `documents` → `privacy_notice` z `GET /legal-documents` a zaznamená, že se zobrazil. */}
    </Screen>
  );
}

const styles = StyleSheet.create({ notice: { fontSize: 15, color: colors.muted } });
