import type { OwnDevice } from './useDevices';

/** Místní čas telefonu jako UTC instant, jak ho posílá server (`2026-12-17T08:30:05Z`); testy a ukázky nezávisí na pásmu. */
export const localInstant = (month: number, day: number, hour: number, minute: number): string => new Date(2026, month - 1, day, hour, minute, 5).toISOString().replace('.000', '');

/** „Dnes“ ve fixtures a ukázkách: sobota 19. 12. 2026, 18:00 místního času. */
export const now = new Date(2026, 11, 19, 18, 0, 0);

export const thisPhone: OwnDevice = { id: '0195f3a2-8d10-7a44-8e21-6b7c8d9e0f01', platform: 'ios', signed_in_at: localInstant(12, 1, 9, 0), last_used_at: localInstant(12, 19, 17, 58), current: true };

/** Starý telefon, naposledy použitý předevčírem (hodnota `signed_in_at` se podepisuje přesně tak, jak ji vrátil server). */
export const lostPhone: OwnDevice = { id: '0195f3a2-8d10-7a44-8e21-6b7c8d9e0f12', platform: 'android', signed_in_at: localInstant(12, 17, 8, 30), last_used_at: localInstant(12, 17, 14, 2), current: false };

/** Druhý iPhone, naposledy použitý dnes ráno. */
export const secondPhone: OwnDevice = { id: '0195f3a2-8d10-7a44-8e21-6b7c8d9e0f23', platform: 'ios', signed_in_at: localInstant(12, 10, 7, 0), last_used_at: localInstant(12, 19, 7, 15), current: false };

/** Zařízení bez přihlášení: už odhlášené. */
export const signedOutPhone: OwnDevice = { id: '0195f3a2-8d10-7a44-8e21-6b7c8d9e0f34', platform: 'ios', signed_in_at: localInstant(11, 20, 12, 0), last_used_at: null, current: false };
