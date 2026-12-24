import type { ConversationEntry } from '@/conversation/conversationSource';
import { erasedEntry, type ErasedRow } from './erased/erasedEntry';

/** Řádky, které dávají druhy záznamů s vlastním modulem. */
export type KindRow = ErasedRow;

/** Druh záznamu, který se neukáže podle toho, co nese (text, karta, blok), ale po svém. */
type EntryKind = (entry: ConversationEntry) => readonly KindRow[];

/** Druhy záznamů s vlastním řádkem podle `kind` ze serveru. Nový druh je nový záznam tady. */
const entryKinds: Readonly<Record<string, EntryKind>> = {
  erased: erasedEntry,
};

/** Řádky záznamu z modulu jeho druhu; `null`, když druh vlastní modul nemá. */
export const rowsOfKind = (entry: ConversationEntry): readonly KindRow[] | null => (Object.hasOwn(entryKinds, entry.kind) ? (entryKinds[entry.kind]?.(entry) ?? null) : null);
