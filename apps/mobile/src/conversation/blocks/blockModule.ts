import type { components } from '@remeslobot/contracts';
import type { CardContent } from '@/ui/conversation/widget/kinds/card/cardContent';
import type { DrawerSectionName } from '@/drawer/sections/drawerSection';

/** Blok v rozhovoru (`ConversationBlock` z kontraktu); druh je `type`, tvar `slots` určuje druh. */
export type ConversationBlock = components['schemas']['ConversationBlock'];

export type BlockType = ConversationBlock['type'];

/** Data bloku druhu `Type`, jak je posílá server. */
export type BlockSlots<Type extends BlockType> = Extract<ConversationBlock, { type: Type }>['slots'];

/**
 * Co blok potřebuje mimo svá data: dnešek firmy (`YYYY-MM-DD`), ať zvýrazní dnešní den, a jak otevřít
 * šuplík, kam blok odkazuje: přihrádku (shrnutí toho, co se Bára naučila, vede do Dohod) nebo detail
 * člověka (návštěvy vedou k zákazníkovi, #602).
 */
export type BlockContext = { readonly today: string; readonly openSection: (name: DrawerSectionName) => void; readonly openPerson: (personId: string) => void };

/**
 * Modul bloku: z dat bloku složí obsah karty widgetu (návrh 7f: hlavička, řádky, věta). Nový
 * druh bloku = nový modul a záznam v `conversationBlocks`, rozhovor se podle druhu nevětví.
 */
export type BlockModule<Type extends BlockType> = (slots: BlockSlots<Type>, context: BlockContext) => CardContent;
