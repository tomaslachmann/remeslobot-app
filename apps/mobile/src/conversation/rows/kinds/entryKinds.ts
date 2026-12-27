import type { ConversationDay, ConversationEntry } from '@/conversation/conversationSource';
import type { EntryKind, KindRow } from './entryKind';
import { erasedEntry } from './erased/erasedEntry';
import { photoEntry } from './photo/photoEntry';

export type { KindRow } from './entryKind';

/** Druhy záznamů s vlastním modulem podle `kind` ze serveru. Nový druh je nový záznam tady. */
const entryKinds: Readonly<Record<string, EntryKind>> = {
  erased: erasedEntry,
  file_user: photoEntry,
};

const kindOf = (entry: ConversationEntry): EntryKind | null => (Object.hasOwn(entryKinds, entry.kind) ? (entryKinds[entry.kind] ?? null) : null);

/** Řádky záznamu z modulu jeho druhu; `null`, když druh vlastní modul nemá. */
export const rowsOfKind = (entry: ConversationEntry): readonly KindRow[] | null => kindOf(entry)?.rows(entry) ?? null;

/** Složený seznam řádků po úpravách všech druhů. */
export const arrangedByKind = <Row extends { readonly view: string }>(rows: readonly Row[]): readonly Row[] => Object.values(entryKinds).reduce((arranged, kind) => kind.arrange(arranged), rows);

/** Tahy a záznamy, jejichž obsah z rozhovoru zmizel: koncept, přemýšlení ani karty k nim telefon nedrží. */
export const forgottenIds = (pages: readonly ConversationDay[]): ReadonlySet<string> => new Set(pages.flatMap(({ entries }) => entries.flatMap((entry) => kindOf(entry)?.forgets(entry) ?? [])));
