import { Stack } from 'expo-router';
import { backOnlyHeader } from '../../ui/screen/stackOptions';

export const unstable_settings = { anchor: 'index' };

/** Přihlášený uživatel bez telefonu (po Apple či Google) ho musí doplnit (#13). */
export default function CompletionLayout() {
  return (
    <Stack screenOptions={backOnlyHeader}>
      <Stack.Screen name="index" options={{ headerShown: false }} />
      <Stack.Screen name="missing-phone-number" />
      <Stack.Screen name="missing-phone-code" />
    </Stack>
  );
}
