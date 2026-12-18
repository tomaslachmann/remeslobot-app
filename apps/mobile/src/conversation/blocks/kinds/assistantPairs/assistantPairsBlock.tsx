import type { BlockModule } from '@/conversation/blocks/blockModule';
import { blockTexts } from '@/conversation/blocks/blockTexts';
import { AssistantPairList } from './AssistantPairList';

/**
 * Nabídka čtyř dvojic jméno a hlas (#1649, #1650): jméno a pod ním popis hlasu, jak ho posílá server.
 * Ťuknutí na dvojici pošle Báře větu (zápis dělá ona nástrojem), ukázku hlasu přehraje `AssistantPairList`.
 * TODO(#18): skutečné ukázky; do té doby je `sample_url` prázdné a tlačítko ukázky se neukáže.
 */
export const assistantPairsBlock: BlockModule<'assistant_pairs'> = ({ pairs }, { sendText, busy }) => ({
  header: { icon: 'handshakeLine', title: blockTexts.assistantPairs.title },
  rows: [<AssistantPairList key="pairs" pairs={pairs} sendText={sendText} busy={busy} />],
});
