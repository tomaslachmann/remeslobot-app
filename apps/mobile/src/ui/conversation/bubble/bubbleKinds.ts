import type { BubbleKind } from './bubbleKind';
import { bubbleForms } from './forms/bubbleForms';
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

/** Co druh bubliny potřebuje o mluvčím znát (u zákazníka jméno a ID, u tebe nic). */
export type BubbleAuthor<Kind extends BubbleKindName> = Parameters<(typeof kinds)[Kind]['look']> extends [infer Author] ? Author : object;

export const bubbleKinds: { readonly [Kind in BubbleKindName]: BubbleKind<BubbleAuthor<Kind>> } = kinds;

/** Bublina druhu `kind` pro mluvčího: strana, velikost, barvy a jméno mluvčího pro čtečku. */
export function bubbleFor<Kind extends BubbleKindName>(kind: Kind, author: BubbleAuthor<Kind>) {
  const { side, form, look, speaker } = bubbleKinds[kind];

  return { side: bubbleSides[side], form: bubbleForms[form], look: look(author), speaker: speaker(author) };
}
