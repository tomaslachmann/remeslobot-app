import type { BiometricKind } from './BiometricLock';

/** Texty závislé na tom, čím se telefon ověřuje (návrh 14a kreslí Face ID, otisk je jeho obdoba). */
export const biometricTexts: Record<BiometricKind, { offerTitle: string; enable: string; unlock: string }> = {
  faceId: { offerTitle: 'Příště se přihlásíš obličejem?', enable: 'Zapnout Face ID', unlock: 'Přihlásit obličejem' },
  fingerprint: { offerTitle: 'Příště se přihlásíš otiskem?', enable: 'Zapnout otisk', unlock: 'Přihlásit otiskem' },
};

export const biometricOfferTexts = { subtitle: 'Nebudeš čekat na SMS, ani v rukavicích na stavbě.', decline: 'Teď ne' };

export const biometricUnlockTexts = { greeting: 'Ahoj.', verifying: 'Ověřuju…', usePhone: 'Použít telefonní číslo' };
