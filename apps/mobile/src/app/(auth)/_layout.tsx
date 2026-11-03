import { Stack } from 'expo-router';
import { backOnlyHeader } from '../../ui/stackOptions';

export const unstable_settings = { anchor: 'welcome' };

/** Nepřihlášený uživatel: uvítání, telefon s kódem, Apple a Google, souhlasy při registraci. */
export default function AuthLayout() {
  return (
    <Stack screenOptions={backOnlyHeader}>
      <Stack.Screen name="welcome" options={{ headerShown: false }} />
      <Stack.Screen name="phone" />
      <Stack.Screen name="code" />
      <Stack.Screen name="consents" />
    </Stack>
  );
}
