import { Stack } from 'expo-router';
import { useDeviceRegistration } from '../../device/useDeviceRegistration';
import { backOnlyHeader } from '../../ui/screen/stackOptions';

/** Dokument otevřený odkazem zvenku nebo po obnovení trasy se vrátí na hlavní obrazovku. */
export const unstable_settings = { anchor: 'index' };

/**
 * Přihlášený uživatel s úplným účtem. Zařízení s push tokenem se registruje tady. Dokument
 * k přečtení (#342) má hlavičku se zpět, ostatní obrazovky bez hlavičky (místnost #183 má
 * vlastní s pilulkou Báry).
 */
export default function AppLayout() {
  useDeviceRegistration();

  return (
    <Stack screenOptions={{ headerShown: false }}>
      <Stack.Screen name="index" />
      <Stack.Screen name="document" options={backOnlyHeader} />
      <Stack.Screen name="companies/[company]/rooms/[room]" />
    </Stack>
  );
}
