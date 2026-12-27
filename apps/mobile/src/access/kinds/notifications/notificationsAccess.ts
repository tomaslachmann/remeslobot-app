import type { AccessKind } from '@/access/AccessKind';
import { nativeAccess } from '@/access/nativeAccess';
import type { PhonePush } from '@/device/push/PushToken';

const NATIVE = 'ExpoPushTokenManager';

/** Sestavení bez oznámení (`EXPO_PUBLIC_PUSH=off`, viz `app.config.ts`): telefon by oprávnění dal, ale token ne. */
const enabled = process.env.EXPO_PUBLIC_PUSH !== 'off';

const native = nativeAccess(NATIVE, async () => {
  const Notifications = await import('expo-notifications');
  const { granted } = await Notifications.requestPermissionsAsync();
  // Po povolení si řekne o token; aplikace ho dostane událostí (`phonePush.onToken`) a zaregistruje. Neúspěch povolení nemění:
  // token se zkusí znovu při návratu do popředí a při startu.
  if (granted) void Notifications.getDevicePushTokenAsync().catch(() => undefined);

  return { granted };
});

/**
 * Oznámení telefonu (`expo-notifications` 58.1.11: `requestPermissionsAsync`). Jen oprávnění a nativní token zařízení
 * (APNs, FCM); služba Expo Push se nepoužívá, posílá server sám (rozhodnutí zakladatele 27. 12. 2026 v #304).
 */
export const notificationsAccess: AccessKind = { ...native, available: () => enabled && native.available() };

/** Co telefon řekl na oznámení; `unasked` = systém se ještě neptal (nový nebo přeinstalovaný telefon). */
export type NotificationsPermission = 'granted' | 'denied' | 'unasked';

/** Stav oprávnění bez dotazu člověka. Balíček se načítá až při volání (bez nativního modulu by import shodil aplikaci). */
export const notificationsPermission = async (): Promise<NotificationsPermission> => {
  const { granted, status } = await (await import('expo-notifications')).getPermissionsAsync();
  if (granted) return 'granted';

  return status === 'undetermined' ? 'unasked' : 'denied';
};

/** Push token telefonu z `expo-notifications`; událost o tokenu přijde po každém jeho získání i po výměně systémem. */
export const phonePush: PhonePush = {
  token: async () => {
    if (!notificationsAccess.available() || (await notificationsPermission()) !== 'granted') return null;
    const { data } = await (await import('expo-notifications')).getDevicePushTokenAsync();

    return String(data);
  },
  onToken: (listener) => {
    if (!notificationsAccess.available()) return () => undefined;
    let stopped = false;
    let stop = () => undefined as void;
    void import('expo-notifications').then(({ addPushTokenListener }) => {
      if (stopped) return;
      const subscription = addPushTokenListener(({ data }) => listener(String(data)));
      stop = () => subscription.remove();
    });

    return () => {
      stopped = true;
      stop();
    };
  },
};
