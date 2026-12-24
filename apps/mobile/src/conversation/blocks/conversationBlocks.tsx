import { StyleSheet, View } from 'react-native';
import { Button } from '@/ui/controls/button/Button';
import { Widget } from '@/ui/conversation/widget/Widget';
import { useAssistant } from '@/ui/identity/assistant/assistantIdentity';
import { spacing } from '@/ui/theme';
import type { BlockContent, BlockContext, BlockModule, BlockSlots, BlockType, ConversationBlock } from './blockModule';
import { assistantPairsBlock } from './kinds/assistantPairs/assistantPairsBlock';
import { freeTimeBlock } from './kinds/freeTime/freeTimeBlock';
import { handoverProtocolBlock } from './kinds/handoverProtocol/handoverProtocolBlock';
import { learnedWeekBlock } from './kinds/learnedWeek/learnedWeekBlock';
import { paperBlock } from './kinds/paper/paperBlock';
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
  assistant_pairs: assistantPairsBlock,
  handover_protocol: handoverProtocolBlock,
  paper: paperBlock,
};

/** Druh, který tahle verze aplikace zná; novější server může poslat i jiný, ten se přeskočí. */
export const isKnownBlock = (block: ConversationBlock) => Object.hasOwn(conversationBlocks, block.type);

/** Obsah karty bloku a odkaz pod ní z modulu jeho druhu. */
function contentOf<Type extends BlockType>(type: Type, slots: BlockSlots<Type>, context: BlockContext): BlockContent {
  const module: BlockModule<Type> = conversationBlocks[type];

  return module(slots, context);
}

/**
 * Blok, jak ho Bára podá v rozhovoru: karta widgetu s obsahem z modulu druhu a pod ní případný
 * odkaz zarovnaný vlevo (návrh 7f). Blok, který právě přišel (`arriving`), jednou vyjede
 * a zazáří jako každý widget; starší v rozhovoru stojí.
 */
export function BlockView({ block, arriving = false, ...context }: { readonly block: ConversationBlock; readonly arriving?: boolean } & Omit<BlockContext, 'assistant'>) {
  const assistant = useAssistant();
  const { link, below, ...card } = contentOf(block.type, block.slots, { ...context, assistant });

  return (
    <View style={styles.block}>
      <Widget kind="card" content={card} arriving={arriving} />
      {link ? (
        <View style={styles.link}>
          <Button variant="link" label={link.label} onPress={link.onPress} />
        </View>
      ) : null}
      {below ? <View style={styles.link}>{below}</View> : null}
    </View>
  );
}

const styles = StyleSheet.create({
  block: { gap: spacing.sm },
  link: { alignSelf: 'flex-start' },
});
