import { useRouter } from 'expo-router';
import { useCallback, useRef } from 'react';
import type { RequestKey } from '@/api/idempotency/RequestKey';
import { isCode, type Rejected } from '@/api/rejection';
import { useServices } from '@/services/ServicesContext';
import { CodeStep } from '@/signIn/code/CodeStep';
import type { SentPhoneCode } from '@/signIn/phone/requestPhoneCode';
import { submitSignIn } from '@/signIn/submitSignIn';
import { Button } from '@/ui/controls/button/Button';
import { confirmEmailCode, requestEmailCode } from './requestEmailCode';

type Props = { email: string; sent: SentPhoneCode | undefined };

/**
 * Kód z e-mailu při registraci (#210). Ukáže se jen tehdy, když server registraci bez ověřeného e-mailu odmítne.
 * Po ověření pošle čekající přihlášení s dokladem znovu a pokračuje se na souhlasy.
 */
export function EmailCodeScreen({ email, sent }: Props) {
  return sent === undefined ? null : <EmailCodeForm email={email} sent={sent} />;
}

function EmailCodeForm({ email, sent }: { email: string; sent: SentPhoneCode }) {
  const router = useRouter();
  const services = useServices();
  // Kód platí jen jednou: po výpadku registrace se znovu neověřuje, použije se už vydaný doklad.
  const verified = useRef<{ code: string; proof: string } | null>(null);

  const submit = useCallback(
    async (key: RequestKey, code: string): Promise<Rejected | undefined> => {
      if (verified.current?.code !== code) {
        const confirmed = await confirmEmailCode(services.api, email, code, key);
        if (confirmed.status === 'rejected') return confirmed;
        verified.current = { code, proof: confirmed.proof };
      }
      const pending = services.pending.get();
      // Restart aplikace údaje přihlášení ztratil: začíná se od uvítání jako u souhlasů.
      if (pending === null) {
        router.replace('/(auth)');

        return;
      }
      const credentials = { ...pending.credentials, email, email_proof: verified.current.proof };
      const outcome = await submitSignIn(services, pending.method, credentials, null, key);
      if (outcome.status === 'consentsRequired') router.push('/consents');
      if (outcome.status !== 'rejected') return;
      if (isCode(outcome.rejection.code, 'email_unverified')) verified.current = null;

      return outcome;
    },
    [services, email, router],
  );
  const resend = useCallback((key: RequestKey) => requestEmailCode(services.api, email, key), [services, email]);

  return (
    <CodeStep
      title="Zadej kód z e-mailu"
      subtitle={`Poslali jsme ho na ${email}.`}
      inputLabel="Kód z e-mailu"
      sent={sent}
      submit={submit}
      resend={resend}
      extraAction={<Button label="Změnit e-mail" variant="link" onPress={() => router.back()} />}
    />
  );
}
