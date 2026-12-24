import type { BlockModule } from '@/conversation/blocks/blockModule';
import { blockTexts } from '@/conversation/blocks/blockTexts';

/**
 * Napsaný nebo upravený dokument (#2286): název a pod kartou otevření PDF. Tlačítko skládá obrazovka rozhovoru
 * (`paperPdf`), ať registr bloků nezávisí na službách aplikace.
 */
export const paperBlock: BlockModule<'paper'> = ({ paper_id, title }, { paperPdf }) => ({
  header: { icon: 'notepadLine', title: blockTexts.paper },
  text: { body: title },
  ...(paperPdf === undefined ? {} : { below: paperPdf(paper_id, title) }),
});
