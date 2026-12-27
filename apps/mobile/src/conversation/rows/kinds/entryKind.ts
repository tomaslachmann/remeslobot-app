import type { ConversationEntry } from '@/conversation/conversationSource';
import type { ErasedRow } from './erased/erasedEntry';
import type { PhotoRow } from './photo/photoEntry';

/** Řádky, které dávají druhy záznamů s vlastním modulem. */
export type KindRow = ErasedRow | PhotoRow;

/** Druh záznamu, který se neukáže podle toho, co nese (text, karta, blok), ale po svém. */
export type EntryKind = {
  readonly rows: (entry: ConversationEntry) => readonly KindRow[];
  /** Co druh upraví na složeném seznamu řádků; cizí řádky nechá být. */
  readonly arrange: <Row extends { readonly view: string }>(rows: readonly Row[]) => readonly Row[];
  /** ID tahů a záznamů, ke kterým si telefon nesmí nechat žádný obsah. */
  readonly forgets: (entry: ConversationEntry) => readonly string[];
};
