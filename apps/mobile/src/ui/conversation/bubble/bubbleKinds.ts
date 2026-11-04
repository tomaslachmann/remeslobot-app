import type { BubbleKind } from './bubbleKind';
import { bubbleForms, type BubbleFormName, type BubbleStamp } from './forms/bubbleForms';
import { bubbleSides } from './forms/bubbleSides';
import { assistantBubble } from './kinds/assistant/assistantBubble';
import { customerBubble } from './kinds/customer/customerBubble';
import { toAssistantBubble } from './kinds/toAssistant/toAssistantBubble';
import { tradesmanBubble } from './kinds/tradesman/tradesmanBubble';

/**
 * Registr druhů bubliny podle mluvčího: tvoje zpráva Báře v rozhovoru a v místnosti zákazník,
 * Bára jako AI a ty osobně. Nový druh = nový modul a záznam tady, bublina se podle druhu
 * nevětví.
 */
const kinds = {
  toAssistant: toAssistantBubble,
  customer: customerBubble,
  assistant: assistantBubble,
  tradesman: tradesmanBubble,
} as const;

export type BubbleKindName = keyof typeof kinds;

type FormOf<Kind extends BubbleKindName> = (typeof kinds)[Kind]['form'];

/** Co druh bubliny potřebuje o mluvčím znát (u zákazníka jméno a ID, u tebe nic). */
export type BubbleAuthor<Kind extends BubbleKindName> = Kind extends BubbleKindName
  ? (typeof kinds)[Kind] extends BubbleKind<infer Author, BubbleFormName>
    ? Author
    : never
  : never;

/** Co bublina druhu potřebuje od obrazovky: v místnosti čas a kanál, v rozhovoru nic. */
export type BubbleKindStamp<Kind extends BubbleKindName> = BubbleStamp<FormOf<Kind>>;

const bubbleKinds: { readonly [Kind in BubbleKindName]: BubbleKind<BubbleAuthor<Kind>, FormOf<Kind>> } = kinds;

/** Tvar bubliny s podrobnostmi popisku z údajů obrazovky. */
function formFor<Form extends BubbleFormName>(name: Form, stamp: BubbleStamp<Form>) {
  const { message, frame, text, details, Label } = bubbleForms[name];

  return { message, frame, text, Label, details: details(stamp) };
}

/** Bublina druhu `kind`: strana, tvar s podrobnostmi popisku, barvy a podpis mluvčího. */
export function bubbleFor<Kind extends BubbleKindName>(kind: Kind, input: BubbleAuthor<Kind> & BubbleKindStamp<Kind>) {
  const { side, form, look, signature } = bubbleKinds[kind];

  return { side: bubbleSides[side], form: formFor(form, input), look: look(input), signature: signature(input) };
}
