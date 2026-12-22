import { Stack } from 'expo-router';
import { useDeviceRegistration } from '@/device/useDeviceRegistration';
import { SessionAssistant } from '@/session/assistant/SessionAssistant';
import { useForgetDataOnSignOut } from '@/session/useForgetDataOnSignOut';
import { backOnlyHeader } from '@/ui/screen/stackOptions';

/** Dokument otevřený odkazem zvenku nebo po obnovení trasy se vrátí na hlavní obrazovku. */
export const unstable_settings = { anchor: 'index' };

const drawerEntrySheet = { presentation: 'transparentModal', animation: 'none' } as const;

/**
 * Přihlášený uživatel s úplným účtem. Zařízení s push tokenem se registruje tady; po odhlášení
 * se odsud zapomenou data načtená ze serveru (#315). Dokument
 * k přečtení (#342) má hlavičku se zpět, ostatní obrazovky bez hlavičky (místnost #183 má
 * vlastní s pilulkou Báry). Vstup do šuplíku (#878) a detail po klepnutí na kalendář (#606) jsou spodní list
 * přes rozhovor: trasa je průhledná a bez vlastního přechodu, vyjetí a ztmavení dělá list sám.
 * Jméno a tvary parťáka firmy (#457) dostanou všechny obrazovky odsud (`SessionAssistant`).
 */
export default function AppLayout() {
  useDeviceRegistration();
  useForgetDataOnSignOut();

  return (
    <SessionAssistant>
      <Stack screenOptions={{ headerShown: false }}>
        <Stack.Screen name="index" />
        <Stack.Screen name="document" options={backOnlyHeader} />
        <Stack.Screen name="companies/[company]/rooms/[room]" />
        <Stack.Screen name="companies/[company]/drawer/index" options={drawerEntrySheet} />
        <Stack.Screen name="companies/[company]/calendar/[kind]" options={drawerEntrySheet} />
        <Stack.Screen name="companies/[company]/drawer/all" />
        <Stack.Screen name="companies/[company]/drawer/sections/[section]" />
        <Stack.Screen name="companies/[company]/drawer/searches/[search]" />
        <Stack.Screen name="companies/[company]/drawer/jobs/[job]" />
        <Stack.Screen name="companies/[company]/drawer/people/[person]" />
        <Stack.Screen name="companies/[company]/drawer/days/[date]" />
        <Stack.Screen name="companies/[company]/account" />
      </Stack>
    </SessionAssistant>
  );
}
