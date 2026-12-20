import { nativeAccess } from '@/access/nativeAccess';

/** Kalendář telefonu (`expo-calendar`, dokumentace SDK 58: `requestCalendarPermissions`); Bára z něj čte jen obsazené časy. */
export const calendarAccess = nativeAccess('CalendarNext', async () => (await import('expo-calendar')).requestCalendarPermissions());
