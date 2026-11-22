import { Widget } from '@/ui/conversation/widget/Widget';
import type { CardContent } from '@/ui/conversation/widget/kinds/card/cardContent';
import type { BlockContext, BlockModule, BlockSlots, BlockType, ConversationBlock } from './blockModule';
import { freeTimeBlock } from './kinds/freeTime/freeTimeBlock';
import { learnedWeekBlock } from './kinds/learnedWeek/learnedWeekBlock';
import { scheduleDayBlock } from './kinds/scheduleDay/scheduleDayBlock';
import { scheduleMonthBlock } from './kinds/scheduleMonth/scheduleMonthBlock';
import { scheduleWeekBlock } from './kinds/scheduleWeek/scheduleWeekBlock';
import { visitsBlock } from './kinds/visits/visitsBlock';

/**
 * Registr bloků v rozhovoru (#531): každý druh z kontraktu má modul, který z dat složí kartu.
 * Typ vyžaduje modul pro každý druh `ConversationBlock`, takže nový druh v kontraktu bez modulu
 * neprojde typovou kontrolou. Rozhovor se podle druhu nevětví.
 */
export const conversationBlocks: { readonly [Type in BlockType]: BlockModule<Type> } = {
  schedule_day: scheduleDayBlock,
  schedule_week: scheduleWeekBlock,
  schedule_month: scheduleMonthBlock,
  free_time: freeTimeBlock,
  visits: visitsBlock,
  learned_week: learnedWeekBlock,
};

/** Druh, který tahle verze aplikace zná; novější server může poslat i jiný, ten se přeskočí. */
export const isKnownBlock = (block: ConversationBlock) => Object.hasOwn(conversationBlocks, block.type);

/** Obsah karty bloku z modulu jeho druhu. */
function contentOf<Type extends BlockType>(type: Type, slots: BlockSlots<Type>, context: BlockContext): CardContent {
  const module: BlockModule<Type> = conversationBlocks[type];

  return module(slots, context);
}

/**
 * Blok, jak ho Bára podá v rozhovoru: karta widgetu s obsahem z modulu druhu. Blok, který právě
 * přišel (`arriving`), jednou vyjede a zazáří jako každý widget; starší v rozhovoru stojí.
 */
export function BlockView({ block, arriving = false, ...context }: { readonly block: ConversationBlock; readonly arriving?: boolean } & BlockContext) {
  return <Widget kind="card" content={contentOf(block.type, block.slots, context)} arriving={arriving} />;
}
