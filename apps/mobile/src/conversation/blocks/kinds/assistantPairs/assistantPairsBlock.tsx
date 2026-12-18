import { ListRow } from '@/ui/drawer/listRow/ListRow';
import type { BlockModule } from '@/conversation/blocks/blockModule';
import { blockTexts } from '@/conversation/blocks/blockTexts';

/**
 * Nabídka čtyř dvojic jméno a hlas (#1649): jméno a pod ním popis hlasu, jak ho posílá server. Výběr ťuknutím
 * a ukázka hlasu jsou #1650; do té doby řemeslník volí větou.
 * TODO(#1650): ťuknutí na dvojici a přehrání ukázky.
 */
export const assistantPairsBlock: BlockModule<'assistant_pairs'> = ({ pairs }) => ({
  header: { icon: 'handshakeLine', title: blockTexts.assistantPairs.title },
  rows: pairs.map((pair) => <ListRow key={pair.key} title={pair.name} subtitle={`${pair.voice} · ${pair.description}`} />),
});
