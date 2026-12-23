import type { BlockModule } from '@/conversation/blocks/blockModule';
import { handoverTexts } from '@/handover/handoverTexts';

/**
 * Připravený předávací protokol (#280): název zakázky a pod kartou odkaz na obrazovku protokolu,
 * kde se zákazník podepíše prstem.
 */
export const handoverProtocolBlock: BlockModule<'handover_protocol'> = ({ protocol_id, job }, { protocolLink }) => ({
  header: { icon: 'notepadLine', title: handoverTexts.title },
  text: { body: job },
  ...(protocolLink === undefined ? {} : { below: protocolLink(protocol_id) }),
});
