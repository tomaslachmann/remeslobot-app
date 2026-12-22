import { useRouter } from 'expo-router';
import { useCallback, useRef, useState } from 'react';
import type { RequestKey } from '@/api/idempotency/RequestKey';
import { useIdempotentWrite } from '@/api/idempotency/useIdempotentWrite';
import { isCode } from '@/api/rejection';
import { useServices } from '@/services/ServicesContext';
import { phoneCodeParams } from '@/signIn/phone/phoneCodeParams';
import type { PendingSignIn } from '@/signIn/SignInCredentials';
import { submitSignIn } from '@/signIn/submitSignIn';
import { Button } from '@/ui/controls/button/Button';
import { TextField } from '@/ui/controls/field/TextField';
import { Screen } from '@/ui/screen/Screen';
import { requestEmailCode, type EmailCodeSent } from './requestEmailCode';

/** Nejdelší e-mail, který server přijme (`SignInRequest`); delší by odmítl mimo pole. */
const EMAIL_MAX_LENGTH = 254;

/**
 * E-mail nového uživatele po kódu z SMS (#210, návrh 14a „A tvůj e-mail?“); u registrace telefonem
 * povinný. Pošle čekající přihlášení znovu s e-mailem: tvar posoudí server, ještě než přijdou
 * souhlasy, a s platným e-mailem si o ně řekne. Přihlášení s e-mailem pak čeká na obrazovku souhlasů.
 * Když server žádá ověřený e-mail (`email_unverified`), pošle se kód a pokračuje se na jeho obrazovku.
 * Neplatný e-mail je chyba pod polem, jiné odmítnutí (vypršelý kód, výpadek) je v chybě obrazovky.
 */
export function EmailScreen() {
  const router = useRouter();
  const services = useServices();
  const [email, setEmail] = useState('');
  const [error, setError] = useState<string | null>(null);
  const [emailError, setEmailError] = useState<string | null>(null);
  const action = useCallback(
    (key: RequestKey, { method, credentials }: PendingSignIn) => submitSignIn(services, method, credentials, null, key),
    [services],
  );
  const { run, busy, reset } = useIdempotentWrite(action);
  const sendAction = useCallback((key: RequestKey, address: string) => requestEmailCode(services.api, address, key), [services]);
  const sending = useIdempotentWrite(sendAction);
  // Po návratu z obrazovky kódu se na tutéž adresu nový kód neposílá: server by ho hned neposlal.
  const lastSent = useRef<{ address: string; code: EmailCodeSent } | null>(null);

  const verify = async (address: string) => {
    let code = lastSent.current?.address === address ? lastSent.current.code : null;
    if (code === null) {
      const outcome = await sending.run(address);
      if (outcome.status === 'rejected') return setError(outcome.rejection.message);
      code = outcome;
      lastSent.current = { address, code };
    }
    router.push({ pathname: '/email-code', params: { email: address, ...phoneCodeParams(code) } });
  };

  const submit = async () => {
    setError(null);
    setEmailError(null);
    const pending = services.pending.get();
    // Restart aplikace údaje přihlášení ztratil: začíná se od uvítání jako u souhlasů.
    if (pending === null) return router.replace('/(auth)');
    const address = email.trim();
    const outcome = await run({ ...pending, credentials: { ...pending.credentials, email: address } });
    if (outcome.status === 'consentsRequired') router.push('/consents');
    if (outcome.status !== 'rejected') return;
    const { code, message } = outcome.rejection;
    if (isCode(code, 'email_unverified')) return verify(address);
    (isCode(code, 'invalid_email') ? setEmailError : setError)(message);
  };

  return (
    <Screen
      title="A tvůj e-mail?"
      subtitle="Potřebujeme ho k založení účtu."
      error={error}
      actions={<Button label="Pokračovat" onPress={() => void submit()} disabled={email.trim() === ''} busy={busy || sending.busy} />}
    >
      <TextField
        label="E-mail"
        value={email}
        onChangeText={(value) => {
          setEmail(value);
          reset();
          sending.reset();
        }}
        keyboardType="email-address"
        textContentType="emailAddress"
        autoComplete="email"
        autoCapitalize="none"
        autoCorrect={false}
        maxLength={EMAIL_MAX_LENGTH}
        error={emailError}
        autoFocus
      />
    </Screen>
  );
}
