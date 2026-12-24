import type { RowBase } from '@/conversation/rows/conversationRows';
import { silentRow } from '@/conversation/rows/silentRow';
import type { EntryKind } from '../entryKind';

/** Místo po záznamu, který smazal výmaz člověka (#1569): bez textu, karty, bloku i příloh, ať server pošle cokoli. */
export type ErasedRow = RowBase & { readonly view: 'erased' };

export const erasedEntry: EntryKind = {
  // Bez tahu: nad smazané místo nepatří přemýšlení ani karta, které by nesly původní obsah.
  rows: (entry) => [{ ...silentRow, key: entry.id, view: 'erased', seq: entry.seq, turnId: null }],
  // Smazaná místa hned za sebou jsou na obrazovce jedno: z jednoho tahu zbyde zpráva, odpověď i blok a stejná věta
  // několikrát pod sebou nic neříká. Místo nese `seq` posledního z nich, takže viděné místo je vidět celé.
  arrange: (rows) => rows.filter((row, index) => row.view !== 'erased' || rows[index + 1]?.view !== 'erased'),
  forgets: (entry) => [entry.id, ...(entry.turn_id === null ? [] : [entry.turn_id])],
};
