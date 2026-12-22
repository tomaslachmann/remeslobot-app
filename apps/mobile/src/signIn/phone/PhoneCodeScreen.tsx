import { useRouter } from 'expo-router';
import { useCallback, useState } from 'react';
import type { RequestKey } from '@/api/idempotency/RequestKey';
import { useIdempotentWrite } from '@/api/idempotency/useIdempotentWrite';
import { useServices } from '@/services/ServicesContext';
import { Button } from '@/ui/controls/button/Button';
import { Screen } from '@/ui/screen/Screen';
import { CodeInput } from '@/ui/controls/codeInput/CodeInput';
import { formatSeconds, useCountdown } from '@/ui/useCountdown';
import type { PhonePurpose } from './purposes/PhonePurpose';
import { findPhonePurpose } from './purposes/phonePurposes';
import { requestPhoneCode, type SentPhoneCode } from './requestPhoneCode';

type Props = { purposeName: string | undefined; phone: string; sent: SentPhoneCode | undefined; registrationRoute?: '/email' };
type FormProps = Omit<Props, 'purposeName' | 'sent'> & { purpose: PhonePurpose; sent: SentPhoneCode };

/**
 * Kód z SMS (iOS i Android ho nabídnou z klávesnice). Po přihlášení přepne aplikaci stav sezení,
 * nový uživatel bez souhlasů pokračuje registrací (e-mail, pak souhlasy, #210). Počet políček je počet číslic
 * z odpovědi serveru na odeslání kódu (#438).
 */
export function PhoneCodeScreen({ purposeName, sent, ...props }: Props) {
  const purpose = findPhonePurpose(purposeName);

  return purpose === undefined || sent === undefined ? null : <CodeForm purpose={purpose} sent={sent} {...props} />;
}

function CodeForm({ purpose, phone, sent, registrationRoute }: FormProps) {
  const router = useRouter();
  const services = useServices();
  const [code, setCode] = useState('');
  const [codeLength, setCodeLength] = useState(sent.codeLength);
  const [error, setError] = useState<string | null>(null);
  const { remaining, restart } = useCountdown(sent.resendAfter);
  const submitAction = useCallback(
    (key: RequestKey, entered: string) => purpose.submit(services, phone, entered, key),
    [purpose, services, phone],
  );
  const resendAction = useCallback((key: RequestKey) => requestPhoneCode(services.api, phone, key), [services, phone]);
  const submit = useIdempotentWrite(submitAction);
  const resend = useIdempotentWrite(resendAction);

  const confirm = async () => {
    setError(null);
    const outcome = await submit.run(code.trim());
    if (outcome.status === 'rejected') setError(outcome.rejection.message);
    if (outcome.status === 'consentsRequired' && registrationRoute) router.push(registrationRoute);
  };

  const sendAgain = async () => {
    setError(null);
    const outcome = await resend.run();
    // Číslo server přijal už při prvním kódu; kdyby ho teď odmítl, je to chyba obrazovky.
    if (outcome.status !== 'sent') return setError(outcome.rejection.message);
    setCodeLength(outcome.codeLength);
    restart(outcome.resendAfter);
  };

  return (
    <Screen
      title="Zadej kód z SMS"
      subtitle={`Poslali jsme ho na ${phone}.`}
      error={error}
      actions={
        <>
          <Button label="Pokračovat" onPress={() => void confirm()} disabled={code.trim() === ''} busy={submit.busy} />
          <Button
            label={remaining > 0 ? `Poslat znovu za ${formatSeconds(remaining)}` : 'Poslat znovu'}
            variant="secondary"
            onPress={() => void sendAgain()}
            disabled={remaining > 0}
            busy={resend.busy}
          />
        </>
      }
    >
      <CodeInput
        label="Kód z SMS"
        value={code}
        onChange={(value) => {
          setCode(value);
          submit.reset();
        }}
        length={codeLength}
        autoFocus
      />
    </Screen>
  );
}
