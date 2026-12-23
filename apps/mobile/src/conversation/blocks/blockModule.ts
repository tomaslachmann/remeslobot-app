import type { components } from '@remeslobot/contracts';
import type { ReactElement } from 'react';
import type { CardContent } from '@/ui/conversation/widget/kinds/card/cardContent';
import type { DetailRequest } from '@/calendar/detail/detailModule';
import type { DrawerSectionName } from '@/drawer/sections/drawerSection';
import type { Assistant } from '@/ui/identity/assistant/assistantIdentity';

/** Blok v rozhovoru (`ConversationBlock` z kontraktu); druh je `type`, tvar `slots` určuje druh. */
export type ConversationBlock = components['schemas']['ConversationBlock'];

export type BlockType = ConversationBlock['type'];

/** Data bloku druhu `Type`, jak je posílá server. */
export type BlockSlots<Type extends BlockType> = Extract<ConversationBlock, { type: Type }>['slots'];

/**
 * Co blok potřebuje mimo svá data: dnešek firmy (`YYYY-MM-DD`), ať zvýrazní dnešní den, a jak otevřít
 * šuplík, kam blok odkazuje: přihrádku (shrnutí toho, co se Bára naučila, vede do Dohod) nebo detail
 * člověka (návštěvy vedou k zákazníkovi, #602). `protocols` čte a otevírá předávací protokoly (#280); bez něj karta protokolu odkaz nemá. `sendText` pošle Báře větu jako řemeslník a řekne, jestli odešla; `busy`: věta teď odejít nesmí (odesílá se jiná, nebo je připojená karta, jinak by šla jako odpověď na ni). Obojí je z rychlých odpovědí (#1817), ťuknutí na dvojici jméno a hlas je #1650. `assistant` je parťák firmy pro texty v jeho rodě (#457), dodá ho `BlockView`. `openDetail` otevře detail termínu nebo volného okna z kalendáře (#606); bez něj řádky kalendáře nejsou tlačítka, jen se čtou (Storybook).
 */
export type BlockContext = { readonly today: string; readonly openSection: (name: DrawerSectionName) => void; readonly openPerson: (personId: string) => void; readonly protocols?: ProtocolAccess; readonly sendText: (text: string) => Promise<boolean>; readonly busy: boolean; readonly openDetail?: (request: DetailRequest) => void; readonly assistant: Assistant };

/** Předávací protokoly firmy `companyId`: karta protokolu si čte jeho stav a `open` ho otevře k podpisu. */
export type ProtocolAccess = { readonly companyId: string; readonly open: (protocolId: string) => void };

/** Odkaz pod kartou bloku jako podtržený text (návrh 7f, „Otevřít v šuplíku“). */
export type BlockLink = { readonly label: string; readonly onPress: () => void };

/** Co blok ukáže: obsah karty a pod kartou nanejvýš jeden odkaz; odkaz, který si čte stav, dá modul jako vlastní prvek `below`. */
export type BlockContent = CardContent & { readonly link?: BlockLink; readonly below?: ReactElement };

/**
 * Modul bloku: z dat bloku složí obsah karty widgetu (návrh 7f: hlavička, řádky, věta) a případný
 * odkaz pod kartou. Nový druh bloku = nový modul a záznam v `conversationBlocks`, rozhovor se
 * podle druhu nevětví.
 */
export type BlockModule<Type extends BlockType> = (slots: BlockSlots<Type>, context: BlockContext) => BlockContent;
