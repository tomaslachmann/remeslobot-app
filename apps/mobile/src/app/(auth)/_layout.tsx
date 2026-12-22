import { Stack } from 'expo-router';
import { RegistrationFlowProvider } from '@/consents/RegistrationFlow';
import { backOnlyHeader } from '@/ui/screen/stackOptions';

export const unstable_settings = { anchor: 'index' };

/**
 * Nepřihlášený uživatel: uvítání, telefon s kódem a e-mailem (i s kódem z e-mailu), Apple a Google, souhlasy při registraci
 * a dokument k přečtení, který souhlasy otevřou (#178).
 */
export default function AuthLayout() {
  return (
    <RegistrationFlowProvider>
      <Stack screenOptions={backOnlyHeader}>
        <Stack.Screen name="index" options={{ headerShown: false }} />
        <Stack.Screen name="phone" />
        <Stack.Screen name="code" />
        <Stack.Screen name="email" />
        <Stack.Screen name="email-code" />
        <Stack.Screen name="consents" />
        <Stack.Screen name="document" />
      </Stack>
    </RegistrationFlowProvider>
  );
}
