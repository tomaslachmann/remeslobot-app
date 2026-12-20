import { Linking } from 'react-native';
import type { AccessKind, AccessOutcome } from '@/access/AccessKind';
import { accessKindOf } from '@/account/accessGrants/kinds/accessKinds';
import { proposalTexts } from '@/conversation/proposals/proposalTexts';
import type { QuestionContent } from '@/conversation/proposals/kinds/question/questionProposal';
import { labelsFrom } from '@/conversation/proposals/kinds/question/contents/optionLabels/labelsFrom';

const texts = proposalTexts.accessOffer;

const ALLOW = 'allow';

/** Otevře nastavení tohohle telefonu pro aplikaci; když to systém odmítne, ťuknutí nic neudělá. */
const openPhoneSettings = () => void Linking.openSettings().catch(() => undefined);

/**
 * Požádá systém o oprávnění. Nativní chyba (modul nejde načíst, systém žádost shodí) se uživateli neukáže anglicky ani
 * surově: bere se jako odmítnutí (hlášení s odkazem do nastavení), surový text je jen v logu.
 */
const requestOrDenied = async (kind: AccessKind): Promise<AccessOutcome> => {
  try {
    return await kind.request();
  } catch (error) {
    console.warn('Žádost o oprávnění selhala', error);
    return 'denied';
  }
};

/**
 * Nabídka přístupu (#1634, #1635): věta Báry, co z přístupu bude, a pod ní, co s ním uvidí a co ne (obojí ze serveru).
 * „Teď ne“ zapíše server jako odmítnutí na dva týdny. „Povolit“ nejdřív požádá o oprávnění systém telefonu (modul druhu
 * v `accessKinds`) a na server ho pošle až po souhlasu; zamítnutí systémem přístup neudělí a karta řekne, že ho jde povolit
 * v nastavení telefonu. Druh, který tohle sestavení aplikace povolit neumí (oznámení, přesměrování, chybějící nativní
 * modul), „Povolit“ nenabídne, i kdyby ho server poslal.
 */
export const accessOfferContent: QuestionContent<'access_offer'> = (payload) => {
  const kind = accessKindOf(payload.access)?.permission;
  const canAllow = kind?.available() === true;

  return {
    sentence: payload.text,
    note: payload.sees,
    primary: ALLOW,
    labelOf: labelsFrom({ ...(canAllow ? { [ALLOW]: texts.allow } : {}), not_now: texts.notNow }),
    ...(kind && canAllow
      ? {
          beforeAnswer: async (answer) => {
            if (answer.option === ALLOW && (await requestOrDenied(kind)) === 'denied') throw new Error(texts.denied);
          },
        }
      : {}),
    failureAction: { message: texts.denied, label: texts.openSettings, open: openPhoneSettings },
  };
};
