import { nativeAccess } from '@/access/nativeAccess';

/**
 * Kalendář telefonu (`expo-calendar`, dokumentace SDK 58: `requestCalendarPermissions`). Až se čtení kalendáře udělá,
 * bude z něj Bára číst jen obsazené časy; dnes z něj nic nečte. TODO(#498): čtení kalendáře v telefonu.
 */
export const calendarAccess = nativeAccess('CalendarNext', async () => (await import('expo-calendar')).requestCalendarPermissions());
