import { Stack } from 'expo-router';
import { useDeviceRegistration } from '@/device/useDeviceRegistration';
import { backOnlyHeader } from '@/ui/screen/stackOptions';

/** Dokument otevřený odkazem zvenku nebo po obnovení trasy se vrátí na hlavní obrazovku. */
export const unstable_settings = { anchor: 'index' };

const drawerEntrySheet = { presentation: 'transparentModal', animation: 'none' } as const;

/**
 * Přihlášený uživatel s úplným účtem. Zařízení s push tokenem se registruje tady. Dokument
 * k přečtení (#342) má hlavičku se zpět, ostatní obrazovky bez hlavičky (místnost #183 má
 * vlastní s pilulkou Báry). Vstup do šuplíku (#878) je spodní list přes rozhovor: trasa je
 * průhledná a bez vlastního přechodu, vyjetí a ztmavení dělá list sám.
 */
export default function AppLayout() {
  useDeviceRegistration();

  return (
    <Stack screenOptions={{ headerShown: false }}>
      <Stack.Screen name="index" />
      <Stack.Screen name="document" options={backOnlyHeader} />
      <Stack.Screen name="companies/[company]/rooms/[room]" />
      <Stack.Screen name="companies/[company]/drawer/index" options={drawerEntrySheet} />
      <Stack.Screen name="companies/[company]/drawer/all" />
      <Stack.Screen name="companies/[company]/drawer/sections/[section]" />
      <Stack.Screen name="companies/[company]/drawer/searches/[search]" />
      <Stack.Screen name="companies/[company]/drawer/jobs/[job]" />
      <Stack.Screen name="companies/[company]/drawer/people/[person]" />
      <Stack.Screen name="companies/[company]/drawer/days/[date]" />
    </Stack>
  );
}
