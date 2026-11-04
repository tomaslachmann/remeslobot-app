import { useRouter } from 'expo-router';
import { useCallback, useState } from 'react';
import type { RequestKey } from '../../api/idempotency/RequestKey';
import { useIdempotentWrite } from '../../api/idempotency/useIdempotentWrite';
import { useServices } from '../../services/ServicesContext';
import { Button } from '../../ui/button/Button';
import { Screen } from '../../ui/screen/Screen';
import { TextField } from '../../ui/field/TextField';
import { formatSeconds, useCountdown } from '../../ui/useCountdown';
import type { PhonePurpose } from './purposes/PhonePurpose';
import { findPhonePurpose } from './purposes/phonePurposes';
import { requestPhoneCode } from './requestPhoneCode';

type Props = { purposeName: string | undefined; phone: string; resendAfter: number; consentsRoute?: '/consents' };

/**
 * Kód z SMS (iOS i Android ho nabídnou z klávesnice). Po přihlášení přepne aplikaci stav sezení,
 * nový uživatel bez souhlasů pokračuje na obrazovku souhlasů.
 */
export function PhoneCodeScreen({ purposeName, ...props }: Props) {
  const purpose = findPhonePurpose(purposeName);

  return purpose === undefined ? null : <CodeForm purpose={purpose} {...props} />;
}

function CodeForm({ purpose, phone, resendAfter, consentsRoute }: Omit<Props, 'purposeName'> & { purpose: PhonePurpose }) {
  const router = useRouter();
  const services = useServices();
  const [code, setCode] = useState('');
  const [error, setError] = useState<string | null>(null);
  const { remaining, restart } = useCountdown(Number.isFinite(resendAfter) ? resendAfter : 0);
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
    if (outcome.status === 'consentsRequired' && consentsRoute) router.push(consentsRoute);
  };

  const sendAgain = async () => {
    setError(null);
    const outcome = await resend.run();
    if (outcome.status === 'rejected') return setError(outcome.rejection.message);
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
      <TextField
        label="Kód"
        value={code}
        onChangeText={(value) => {
          setCode(value);
          submit.reset();
        }}
        keyboardType="number-pad"
        textContentType="oneTimeCode"
        autoComplete="sms-otp"
        maxLength={16}
        autoFocus
      />
    </Screen>
  );
}
