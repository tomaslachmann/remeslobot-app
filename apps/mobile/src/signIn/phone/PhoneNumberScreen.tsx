import { useRouter, type Href } from 'expo-router';
import { useCallback, useState } from 'react';
import type { RequestKey } from '../../api/idempotency/RequestKey';
import { useIdempotentWrite } from '../../api/idempotency/useIdempotentWrite';
import { useServices } from '../../services/ServicesContext';
import { Button } from '../../ui/controls/button/Button';
import { Screen } from '../../ui/screen/Screen';
import { TextField } from '../../ui/controls/field/TextField';
import { phoneCodeParams } from './phoneCodeParams';
import { findPhonePurpose } from './purposes/phonePurposes';
import { requestPhoneCode } from './requestPhoneCode';

type Props = { purposeName: string | undefined; codeRoute: '/code' | '/missing-phone-code' };

/**
 * Číslo, na které přijde kód z SMS. Společné pro registraci, přihlášení i doplnění telefonu.
 * Chyba čísla (422) je pod polem, které přejde do stavu chyby; jiné odmítnutí (moc pokusů,
 * porucha serveru) se čísla netýká a je v chybě obrazovky.
 */
export function PhoneNumberScreen({ purposeName, codeRoute }: Props) {
  const router = useRouter();
  const { api } = useServices();
  const purpose = findPhonePurpose(purposeName);
  const [phone, setPhone] = useState('');
  const [error, setError] = useState<string | null>(null);
  const [phoneError, setPhoneError] = useState<string | null>(null);
  const action = useCallback((key: RequestKey, number: string) => requestPhoneCode(api, number, key), [api]);
  const { run, busy, reset } = useIdempotentWrite(action);

  if (purpose === undefined) return null;

  const send = async () => {
    setError(null);
    setPhoneError(null);
    const outcome = await run(phone.trim());
    if (outcome.status === 'invalidPhone') return setPhoneError(outcome.rejection.message);
    if (outcome.status === 'rejected') return setError(outcome.rejection.message);
    const href: Href = { pathname: codeRoute, params: { purpose: purpose.name, phone: phone.trim(), ...phoneCodeParams(outcome) } };
    router.push(href);
  };

  return (
    <Screen
      title={purpose.phoneTitle}
      subtitle={purpose.phoneSubtitle}
      error={error}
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
        error={phoneError}
        autoFocus
      />
    </Screen>
  );
}
