import type { BubbleForm } from './bubbleForm';
import { conversationForm } from './conversation/conversationForm';
import { roomForm } from './room/roomForm';

/** Registr tvarů bubliny: zpráva Báře v rozhovoru a bublina v místnosti s popiskem. */
const forms = { conversation: conversationForm, room: roomForm } as const;

export type BubbleFormName = keyof typeof forms;

/** Co tvar potřebuje od obrazovky (v místnosti čas a kanál, v rozhovoru nic). */
export type BubbleStamp<Form extends BubbleFormName> = Form extends BubbleFormName ? ((typeof forms)[Form] extends BubbleForm<infer Stamp> ? Stamp : never) : never;

export const bubbleForms: { readonly [Form in BubbleFormName]: BubbleForm<BubbleStamp<Form>> } = forms;
