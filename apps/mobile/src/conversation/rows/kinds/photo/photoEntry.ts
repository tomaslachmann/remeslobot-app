import { photoTexts } from '@/conversation/composer/photo/photoTexts';
import type { RowBase } from '@/conversation/rows/conversationRows';
import type { EntryKind } from '../entryKind';

/** Fotka, kterou řemeslník poslal (#325): obrázek server v záznamu neposílá, řádek ukáže, že šla, a větu k ní. */
export type PhotoRow = RowBase & { readonly view: 'photo' };

export const photoEntry: EntryKind = {
  rows: (entry) => [{ key: entry.id, view: 'photo', author: entry.author, text: photoTexts.sent(entry.text), seq: entry.seq, turnId: entry.turn_id, arriving: false, complete: true, final: true }],
  arrange: (rows) => rows,
  forgets: () => [],
};
