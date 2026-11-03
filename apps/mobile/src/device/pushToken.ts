import * as Notifications from 'expo-notifications';
import { Platform } from 'react-native';

/** Moje rozhodnutí (implementace): jeden kanál oznámení na Androidu, než přibudou další. */
const ANDROID_CHANNEL = 'default';

/**
 * Nativní push token (APNs, FCM) pro `devices.push_token`. O povolení oznámení se tady
 * neptá: proč je Bára potřebuje, vysvětlí seznámení (#75). Token jde získat i bez povolení,
 * oznámení se ale ukážou až po něm. Když token získat nejde, vrací `null`.
 */
export async function currentPushToken(): Promise<string | null> {
  try {
    if (Platform.OS === 'android') {
      // Android 13+ token bez kanálu nevydá.
      await Notifications.setNotificationChannelAsync(ANDROID_CHANNEL, {
        name: 'Oznámení',
        importance: Notifications.AndroidImportance.HIGH,
      });
    }

    return (await Notifications.getDevicePushTokenAsync()).data;
  } catch {
    return null;
  }
}

/** Služba oznámení může token vyměnit za běhu; nový se hned zaregistruje. */
export function onPushTokenChange(listener: (token: string) => void): () => void {
  const subscription = Notifications.addPushTokenListener((token) => listener(token.data));

  return () => subscription.remove();
}
