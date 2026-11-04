import { useRouter } from 'expo-router';
import { useSignOut } from '../../session/useSignOut';
import { Button } from '../../ui/controls/button/Button';
import { Screen } from '../../ui/screen/Screen';
import { addPhonePurpose } from '../phone/purposes/addPhone/addPhonePurpose';

/**
 * Po přihlášení přes Apple či Google chybí telefon; aplikace se na něj doptá (#13, návrh 14a).
 * Kdo se přihlásil špatným účtem, se odsud odhlásí.
 */
export function MissingPhoneScreen() {
  const router = useRouter();
  const { signOut, busy, error } = useSignOut();

  return (
    <Screen
      title="Chybí nám jen telefon."
      subtitle={addPhonePurpose.phoneSubtitle}
      error={error}
      actions={
        <>
          <Button label="Doplnit telefon" onPress={() => router.push('/missing-phone-number')} disabled={busy} />
          <Button label="Odhlásit" variant="secondary" onPress={() => void signOut()} busy={busy} />
        </>
      }
    />
  );
}
