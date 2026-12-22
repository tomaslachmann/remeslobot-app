import { useRouter } from 'expo-router';
import { useCallback } from 'react';
import type { RequestKey } from '@/api/idempotency/RequestKey';
import { rejected } from '@/api/rejection';
import { useServices } from '@/services/ServicesContext';
import { CodeStep, type SentCode } from '@/signIn/code/CodeStep';
import type { PhonePurpose } from './purposes/PhonePurpose';
import { findPhonePurpose } from './purposes/phonePurposes';
import { requestPhoneCode } from './requestPhoneCode';

type Props = { purposeName: string | undefined; phone: string; sent: SentCode | undefined; registrationRoute?: '/email' };
type FormProps = Omit<Props, 'purposeName' | 'sent'> & { purpose: PhonePurpose; sent: SentCode };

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
  const submit = useCallback(
    async (key: RequestKey, code: string) => {
      const outcome = await purpose.submit(services, phone, code, key);
      if (outcome.status === 'rejected') return outcome;
      if (outcome.status === 'consentsRequired' && registrationRoute) router.push(registrationRoute);
    },
    [purpose, services, phone, registrationRoute, router],
  );
  const resend = useCallback(
    async (key: RequestKey) => {
      const outcome = await requestPhoneCode(services.api, phone, key);

      return outcome.status === 'invalidPhone' ? rejected(outcome.rejection) : outcome;
    },
    [services, phone],
  );

  return (
    <CodeStep title="Zadej kód z SMS" subtitle={`Poslali jsme ho na ${phone}.`} inputLabel="Kód z SMS" sent={sent} submit={submit} resend={resend} />
  );
}
