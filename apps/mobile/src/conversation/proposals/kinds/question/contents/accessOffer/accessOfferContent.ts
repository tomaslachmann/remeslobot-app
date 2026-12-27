import { openPhoneSettings, requestOrDenied } from '@/access/phoneAccess';
import { accessKindOf } from '@/account/accessGrants/kinds/accessKinds';
import { proposalTexts } from '@/conversation/proposals/proposalTexts';
import type { QuestionContent } from '@/conversation/proposals/kinds/question/questionProposal';
import { labelsFrom } from '@/conversation/proposals/kinds/question/contents/optionLabels/labelsFrom';

const texts = proposalTexts.accessOffer;

const ALLOW = 'allow';

/**
 * Nabídka přístupu (#1634, #1635): věta Báry, co z přístupu bude, a pod ní, co s ním uvidí a co ne (obojí ze serveru).
 * „Teď ne“ zapíše server jako odmítnutí na dva týdny. „Povolit“ nejdřív požádá o oprávnění systém telefonu (modul druhu
 * v `accessKinds`) a na server ho pošle až po souhlasu; zamítnutí systémem přístup neudělí a karta řekne, že ho jde povolit
 * v nastavení telefonu. Druh, který tohle sestavení aplikace povolit neumí (přesměrování, chybějící nativní
 * modul), „Povolit“ nenabídne, i kdyby ho server poslal.
 */
export const accessOfferContent: QuestionContent<'access_offer'> = (payload, _references, _reader, assistant) => {
  const module = accessKindOf(payload.access);
  const denied = (module?.denied ?? texts.denied)(assistant);
  const kind = module?.permission;
  const canAllow = kind?.available() === true;

  return {
    sentence: payload.text,
    note: payload.sees,
    primary: ALLOW,
    labelOf: labelsFrom({ ...(canAllow ? { [ALLOW]: texts.allow } : {}), not_now: texts.notNow }),
    ...(kind && canAllow
      ? {
          beforeAnswer: async (answer) => {
            if (answer.option === ALLOW && (await requestOrDenied(kind)) === 'denied') throw new Error(denied);
          },
        }
      : {}),
    failureAction: { message: denied, label: texts.openSettings, open: openPhoneSettings },
  };
};
