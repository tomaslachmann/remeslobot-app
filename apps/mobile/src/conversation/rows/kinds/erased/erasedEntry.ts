import type { ConversationEntry } from '@/conversation/conversationSource';
import type { RowBase } from '@/conversation/rows/conversationRows';
import { silentRow } from '@/conversation/rows/silentRow';

/** Místo po záznamu, který smazal výmaz člověka (#1569): bez textu, karty, bloku i příloh, ať server pošle cokoli. */
export type ErasedRow = RowBase & { readonly view: 'erased' };

export const erasedEntry = (entry: ConversationEntry): readonly ErasedRow[] => [{ ...silentRow, key: entry.id, view: 'erased', seq: entry.seq, turnId: entry.turn_id }];

/**
 * Smazaná místa hned za sebou jsou na obrazovce jedno: z jednoho tahu zbyde zpráva, odpověď i blok a stejná věta
 * několikrát pod sebou nic neříká. Místo nese `seq` posledního z nich, takže viděné místo je vidět celé.
 */
export const onePlaceInARow = <Row extends { readonly view: string }>(rows: readonly Row[]): readonly Row[] =>
  rows.filter((row, index) => row.view !== 'erased' || rows[index + 1]?.view !== 'erased');
