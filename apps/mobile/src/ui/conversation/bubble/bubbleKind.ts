import type { Outline } from '../../controls/frame/frameStyle';
import type { FillColor, TextColor } from '../../theme';
import type { BubbleFormName } from './forms/bubbleForms';
import type { BubbleSideName } from './forms/bubbleSides';

/** Barvy bubliny: podklad, okraj (nebo žádný) a text. */
export type BubbleLook = { readonly background: FillColor; readonly outline: Outline | null; readonly text: TextColor };

/**
 * Druh bubliny podle toho, kdo mluví: strana s ocáskem (mluvčí vlevo, ty vpravo), velikost
 * (rozhovor s Bárou, nebo místnost), barvy a jméno mluvčího pro čtečku. `Author` je to, co druh
 * o mluvčím potřebuje znát (jméno a ID zákazníka, jméno Báry), nebo nic.
 */
export type BubbleKind<Author> = {
  readonly side: BubbleSideName;
  readonly form: BubbleFormName;
  readonly look: (author: Author) => BubbleLook;
  readonly speaker: (author: Author) => string;
};
