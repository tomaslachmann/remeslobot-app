import type { ConversationDay, ConversationEntry } from '@/conversation/conversationSource';
import type { RowBase } from '@/conversation/rows/conversationRows';
import { silentRow } from '@/conversation/rows/silentRow';

/**
 * Doklady, které karty načtených dnů opravdu vystavily (#1508), podle ID karty: z `decided_proposals`, kde server
 * `document_id` dá jen schválení vystavení, které prošlo (neprovedené `failed` doklad nemá). Platí po restartu, po
 * schválení větou i na druhém telefonu: stopu nese den, ne telefon.
 */
/** Vystavený doklad: `title` je druh a číslo ze serveru („Faktura 2026000018“), ať jdou dva doklady rozlišit; `null`, když je server nezná. */
export type IssuedDocument = { readonly id: string; readonly title: string | null };

export const issuedDocumentsOf = (pages: readonly ConversationDay[]): ReadonlyMap<string, IssuedDocument> =>
  new Map(
    pages.flatMap(({ decided_proposals: decided }) =>
      decided.flatMap(({ proposal_id: proposalId, document_id: id, document_kind: kind, document_number: number }) =>
        id === null ? [] : [[proposalId, { id, title: kind === null || number === null ? null : `${kind} ${number}` }] as const],
      ),
    ),
  );

/** „Otevřít PDF“ na místě karty, která doklad vystavila a jejíž kartu rozhovor už nemá (restart, druhý telefon). */
export type IssuedDocumentRow = RowBase & { readonly view: 'issuedDocument'; readonly proposalId: string };

export const issuedDocumentRow = (entry: ConversationEntry, proposalId: string): IssuedDocumentRow => ({
  ...silentRow,
  key: `issued-${proposalId}`,
  view: 'issuedDocument',
  proposalId,
  seq: entry.seq,
  turnId: entry.turn_id,
});
