import type { TextStyle } from 'react-native';
import type { IconButtonKindName } from '@/ui/controls/iconButton/iconButtonKinds';
import type { FrameLook } from '@/ui/controls/frame/frameStyle';
import { barSizes, colors, typography, type FillColor, type TextColor } from '@/ui/theme';
import { hasText } from './hasText';

/** Vzhled pole lišty: rám, písmo, konec pole, mikrofon vedle a jestli je v poli šipka Odeslat. */
export type AskFieldLook = FrameLook & {
  readonly background: FillColor;
  readonly placeholder: TextColor;
  readonly font: TextStyle;
  readonly paddingEnd: number;
  readonly microphone: IconButtonKindName;
  readonly sends: boolean;
};

/**
 * Registr vzhledů pole lišty. Klid (návrh „Lišta · klid“): Plocha bez okraje, nápověda
 * měkkým inkoustem; Šedá by na Ploše měla jen 4.4 : 1 (rozhodnutí manažera k #426). Píšeš
 * (12a): Papír s inkoustovým okrajem, text polotučně, v poli šipka Odeslat a mikrofon
 * ustoupí na Plochu. Pole se podle vzhledu nevětví, bere ho odsud.
 */
export const askFieldLooks = {
  resting: {
    background: colors.fill.surface,
    outline: null,
    placeholder: colors.text.inkSoft,
    font: typography.callout,
    paddingEnd: barSizes.paddingEnd,
    microphone: 'microphone',
    sends: false,
  },
  typing: {
    background: colors.fill.paper,
    outline: { line: colors.line.strong, width: 1 },
    placeholder: colors.text.inkSoft,
    font: typography.calloutStrong,
    paddingEnd: barSizes.typingPaddingEnd,
    microphone: 'microphoneQuiet',
    sends: true,
  },
} as const satisfies Record<string, AskFieldLook>;

/** Vzhled podle toho, co jde odeslat: s textem nebo přiloženou fotkou je to „Píšeš“, jinak (i se samými mezerami) klid. */
export function askFieldLook(text: string, attached = false): AskFieldLook {
  return attached || hasText(text) ? askFieldLooks.typing : askFieldLooks.resting;
}
