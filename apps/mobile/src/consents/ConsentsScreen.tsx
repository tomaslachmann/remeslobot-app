import { useRouter } from 'expo-router';
import { useCallback, useState } from 'react';
import { StyleSheet, Text } from 'react-native';
import type { RequestKey } from '@/api/idempotency/RequestKey';
import { useIdempotentWrite } from '@/api/idempotency/useIdempotentWrite';
import { useServices } from '@/services/ServicesContext';
import { Button } from '@/ui/controls/button/Button';
import { Checkbox } from '@/ui/controls/checkbox/Checkbox';
import { Loading } from '@/ui/screen/Loading';
import { Screen } from '@/ui/screen/Screen';
import { colors, typography } from '@/ui/theme';
import { GenderChoice } from './gender/GenderChoice';
import { register } from './register';
import { useRegistrationFlow } from './RegistrationFlow';
import { registrationOf, type ConsentName, type Registration, type RegistrationGender } from './RegistrationTexts';
import { useRegistrationTexts } from './useRegistrationTexts';

/**
 * Registrace nového uživatele: povinný rod („pan“, „paní“, #1062) a povinné souhlasy, na začátku
 * nevybrané a nezaškrtnuté (#13, #163 A5, A6). Texty souhlasů jsou z `GET /legal-documents` (prostý
 * text, zalomení řádků zůstávají). Bez rodu a všech zaškrtnutých se registrace neodešle; každý
 * souhlas odejde s verzí a otiskem znění.
 * Pod informací pod políčky je samostatný odkaz na každý dokument k přečtení s textem z API
 * (zakladatel u #178: „Samostatný odkaz pod textem“); otevřené dokumenty odejdou s registrací.
 */
export function ConsentsScreen() {
  const router = useRouter();
  const services = useServices();
  const { views } = useRegistrationFlow();
  const { state, reload } = useRegistrationTexts();
  const [gender, setGender] = useState<RegistrationGender | null>(null);
  const [accepted, setAccepted] = useState<ReadonlySet<ConsentName>>(new Set());
  const [error, setError] = useState<string | null>(null);
  const action = useCallback((key: RequestKey, registration: Registration) => register(services, registration, key), [services]);
  const { run, busy, reset } = useIdempotentWrite(action);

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
  // Otevřené dokumenty se čtou až při odeslání: návrat z dokumentu obrazovku nepřekreslí.
  const ready = registrationOf(texts, gender, accepted, []) !== null;

  // Změna vstupu mění tělo požadavku: další odeslání je nová akce s novým klíčem.
  const chooseGender = (next: RegistrationGender) => {
    reset();
    setGender(next);
  };

  const toggle = (name: ConsentName) => {
    const next = new Set(accepted);
    if (!next.delete(name)) next.add(name);
    setAccepted(next);
  };

  // Otevřený dokument mění, co registrace pošle: další odeslání je nový požadavek s novým klíčem.
  const openDocument = (name: string) => {
    reset();
    router.push({ pathname: '/(auth)/document', params: { name } });
  };

  const submit = async () => {
    const registration = registrationOf(texts, gender, accepted, views.all());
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
      actions={<Button label={texts.submit} onPress={() => void submit()} disabled={!ready || reloading} busy={busy} />}
    >
      <GenderChoice value={gender} onChange={chooseGender} />
      {texts.consents.map((field) => (
        <Checkbox key={field.name} label={field.label} checked={accepted.has(field.name)} disabled={reloading} onToggle={() => toggle(field.name)} />
      ))}
      <Text style={styles.notice}>{texts.note}</Text>
      {texts.documents.map((document) => (
        <Button
          key={document.name}
          label={document.title}
          variant="secondary"
          disabled={busy}
          onPress={() => openDocument(document.name)}
        />
      ))}
    </Screen>
  );
}

const styles = StyleSheet.create({ notice: { ...typography.callout, color: colors.text.gray } });
