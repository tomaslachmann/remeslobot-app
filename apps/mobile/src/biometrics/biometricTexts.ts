import type { IconName } from '@/ui/icon/icons';
import type { BiometricKind } from './BiometricLock';

type KindTexts = { offerTitle: string; offerSubtitle: string; enable: string; unlock: string; icon: IconName };

/** Co závisí na tom, čím se telefon ověřuje (návrh 14a kreslí Face ID, otisk je jeho obdoba). */
export const biometricTexts: Record<BiometricKind, KindTexts> = {
  faceId: {
    offerTitle: 'Příště se přihlásíš obličejem?',
    offerSubtitle: 'Nebudeš čekat na SMS, ani v rukavicích na stavbě.',
    enable: 'Zapnout Face ID',
    unlock: 'Přihlásit obličejem',
    icon: 'scanSmileyLine',
  },
  fingerprint: {
    offerTitle: 'Příště se přihlásíš otiskem?',
    offerSubtitle: 'Nebudeš čekat na SMS.',
    enable: 'Zapnout otisk',
    unlock: 'Přihlásit otiskem',
    icon: 'fingerprintLine',
  },
};

/** Čím se v telefonu potvrzuje schválení a odhlášení zařízení; bez biometriky jen kódem. */
export type ConfirmationMethod = BiometricKind | 'passcode';

/** `by`: „potvrdit čím“, `asks`: „telefon se zeptá na co“. */
export const confirmationTexts: Record<ConfirmationMethod, { readonly by: string; readonly asks: string }> = {
  faceId: { by: 'Face ID nebo kódem telefonu', asks: 'Face ID nebo kód' },
  fingerprint: { by: 'otiskem nebo kódem telefonu', asks: 'otisk nebo kód' },
  passcode: { by: 'kódem telefonu', asks: 'kód telefonu' },
};

export const biometricOfferTexts = { decline: 'Teď ne' };

export const biometricUnlockTexts = { greeting: 'Ahoj.', verifying: 'Ověřuju…', usePhone: 'Použít telefonní číslo' };
