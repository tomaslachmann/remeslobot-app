import type { BlockModule } from '@/conversation/blocks/blockModule';
import { handoverTexts } from '@/handover/handoverTexts';
import { ProtocolLink } from './ProtocolLink';

/**
 * Připravený předávací protokol (#280): název zakázky a pod kartou odkaz na obrazovku protokolu,
 * kde se zákazník podepíše prstem.
 */
export const handoverProtocolBlock: BlockModule<'handover_protocol'> = ({ protocol_id, job }, { protocols }) => ({
  header: { icon: 'notepadLine', title: handoverTexts.title },
  text: { body: job },
  ...(protocols === undefined ? {} : { below: <ProtocolLink protocolId={protocol_id} protocols={protocols} /> }),
});
