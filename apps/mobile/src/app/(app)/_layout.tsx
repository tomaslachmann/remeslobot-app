import { Stack } from 'expo-router';
import { useDeviceRegistration } from '../../device/useDeviceRegistration';

/** Přihlášený uživatel s úplným účtem. Zařízení s push tokenem se registruje tady. */
export default function AppLayout() {
  useDeviceRegistration();

  return <Stack screenOptions={{ headerShown: false }} />;
}
