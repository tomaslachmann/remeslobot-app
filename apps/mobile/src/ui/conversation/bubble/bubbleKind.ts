import type { Outline } from '../../controls/frame/frameStyle';
import type { FillColor, TextColor } from '../../theme';
import type { BubbleFormName } from './forms/bubbleForms';
import type { BubbleSideName } from './forms/bubbleSides';
import type { Signature } from './signature';

/** Barvy bubliny: podklad, okraj (nebo žádný) a text. */
export type BubbleLook = { readonly background: FillColor; readonly outline: Outline | null; readonly text: TextColor };

/**
 * Druh bubliny podle toho, kdo mluví: strana s ocáskem (mluvčí vlevo, ty vpravo), tvar
 * (rozhovor s Bárou, nebo místnost s popiskem), barvy a podpis pro popisek i čtečku. `Author`
 * je to, co druh o mluvčím potřebuje znát (jméno a ID zákazníka, jméno Báry), nebo nic.
 */
export type BubbleKind<Author, Form extends BubbleFormName> = {
  readonly side: BubbleSideName;
  readonly form: Form;
  readonly look: (author: Author) => BubbleLook;
  readonly signature: (author: Author) => Signature;
};
