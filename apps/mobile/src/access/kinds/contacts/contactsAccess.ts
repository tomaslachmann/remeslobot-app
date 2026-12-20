import { nativeAccess } from '@/access/nativeAccess';

/** Kontakty telefonu (`expo-contacts`, dokumentace SDK 58: `requestPermissionsAsync`); synchronizace je #238. */
export const contactsAccess = nativeAccess('ExpoContactsNext', async () => (await import('expo-contacts')).requestPermissionsAsync());
