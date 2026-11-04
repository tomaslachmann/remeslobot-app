import { useRouter, type Href } from 'expo-router';
import { useCallback, useState } from 'react';
import type { RequestKey } from '../../api/idempotency/RequestKey';
import { useIdempotentWrite } from '../../api/idempotency/useIdempotentWrite';
import { useServices } from '../../services/ServicesContext';
import { Button } from '../../ui/controls/button/Button';
import { Screen } from '../../ui/screen/Screen';
import { TextField } from '../../ui/controls/field/TextField';
import { findPhonePurpose } from './purposes/phonePurposes';
import { requestPhoneCode } from './requestPhoneCode';

type Props = { purposeName: string | undefined; codeRoute: '/code' | '/missing-phone-code' };

/**
 * Číslo, na které přijde kód z SMS. Společné pro registraci, přihlášení i doplnění telefonu.
 * Zamítnutí serveru se týká čísla, proto je chyba pod polem (pole je ve stavu chyby).
 */
export function PhoneNumberScreen({ purposeName, codeRoute }: Props) {
  const router = useRouter();
  const { api } = useServices();
  const purpose = findPhonePurpose(purposeName);
  const [phone, setPhone] = useState('');
  const [error, setError] = useState<string | null>(null);
  const action = useCallback((key: RequestKey, number: string) => requestPhoneCode(api, number, key), [api]);
  const { run, busy, reset } = useIdempotentWrite(action);

  if (purpose === undefined) return null;

  const send = async () => {
    setError(null);
    const outcome = await run(phone.trim());
    if (outcome.status === 'rejected') return setError(outcome.rejection.message);
    const href: Href = { pathname: codeRoute, params: { purpose: purpose.name, phone: phone.trim(), resendAfter: String(outcome.resendAfter) } };
    router.push(href);
  };

  return (
    <Screen
      title={purpose.phoneTitle}
      subtitle={purpose.phoneSubtitle}
      actions={<Button label="Poslat kód" onPress={() => void send()} disabled={phone.trim() === ''} busy={busy} />}
    >
      <TextField
        label="Telefon"
        value={phone}
        onChangeText={(value) => {
          setPhone(value);
          reset();
        }}
        keyboardType="phone-pad"
        textContentType="telephoneNumber"
        autoComplete="tel"
        placeholder="+420"
        error={error}
        autoFocus
      />
    </Screen>
  );
}
