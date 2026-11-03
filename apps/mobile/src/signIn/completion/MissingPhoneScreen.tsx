import { useRouter } from 'expo-router';
import { Button } from '../../ui/Button';
import { Screen } from '../../ui/Screen';

/** Po přihlášení přes Apple či Google chybí telefon; aplikace se na něj doptá (#13, návrh 14a). */
export function MissingPhoneScreen() {
  const router = useRouter();

  return (
    <Screen
      title="Chybí nám jen telefon."
      subtitle="Telefon potřebujeme, protože přes něj asistent volá a píše zákazníkům."
      actions={<Button label="Doplnit telefon" onPress={() => router.push('/missing-phone-number')} />}
    />
  );
}
