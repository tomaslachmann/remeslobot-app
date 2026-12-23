import type { BlockModule } from '@/conversation/blocks/blockModule';
import { handoverTexts } from '@/handover/handoverTexts';

/**
 * Připravený předávací protokol (#280): název zakázky a pod kartou odkaz na obrazovku protokolu,
 * kde se zákazník podepíše prstem. Podepsaný protokol obrazovka ukáže sama.
 */
export const handoverProtocolBlock: BlockModule<'handover_protocol'> = ({ protocol_id, job }, { openProtocol }) => ({
  header: { icon: 'notepadLine', title: handoverTexts.title },
  text: { body: job },
  ...(openProtocol === undefined ? {} : { link: { label: handoverTexts.open.unsigned, onPress: () => openProtocol(protocol_id) } }),
});
