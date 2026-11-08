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

export const biometricOfferTexts = { decline: 'Teď ne' };

export const biometricUnlockTexts = { greeting: 'Ahoj.', verifying: 'Ověřuju…', usePhone: 'Použít telefonní číslo' };
