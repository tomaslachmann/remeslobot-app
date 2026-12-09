import type { ApiClient, components } from '@remeslobot/contracts';
import { answer } from '@/api/answer';

export type ConversationDay = components['schemas']['ConversationDayResource'];
export type ConversationEntry = components['schemas']['ConversationEntryResource'];

/**
 * Rychlé odpovědi pod zprávou Báry (#1817): server pole u zprávy vynechá, nebo je pošle prázdné
 * neposílá; typ se sjednotí tady, při čtení záznamu, ať ho dál nikdo nehlídá.
 */
export const quickRepliesOf = (entry: ConversationEntry): readonly string[] => entry.quick_replies ?? [];

/** Kolik záznamů přijde najednou; plný počet znamená, že další ještě můžou být. */
export const ENTRIES_PAGE = 100;

/** Odkud se rozhovor čte a kam se píše. Neúspěch vyhodí `Rejection`. */
export type ConversationSource = {
  /** Stránka dne `date`, `null` = dnešek firmy. */
  day: (date: string | null) => Promise<ConversationDay>;
  /** Co přibylo po záznamu `seq`. */
  entriesAfter: (seq: number) => Promise<readonly ConversationEntry[]>;
  /** Zpráva Báře; ID záznamu z telefonu je klíč idempotence téhle zprávy. */
  send: (entryId: string, text: string) => Promise<ConversationEntry>;
  /** Poslední záznam, který byl opravdu vidět na obrazovce. */
  seen: (seq: number) => Promise<unknown>;
};

/** Rozhovor řemeslníka ve firmě `companyId` z API (#218, #220). */
export function apiConversationSource(api: ApiClient, companyId: string, newKey: () => string): ConversationSource {
  const company = { company: companyId };

  return {
    day: (date) =>
      answer(api.GET('/companies/{company}/conversation/day', { params: { path: company, query: date === null ? {} : { date } } })),
    entriesAfter: async (seq) =>
      (
        await answer(
          api.GET('/companies/{company}/conversation/entries', {
            params: { path: company, query: { after_seq: seq, limit: ENTRIES_PAGE } },
          }),
        )
      ).entries,
    send: (entryId, text) =>
      answer(
        api.PUT('/companies/{company}/conversation/messages/{entry}', {
          params: { path: { ...company, entry: entryId } },
          body: { text },
        }),
      ),
    seen: (seq) =>
      answer(
        api.PUT('/companies/{company}/conversation/seen', {
          params: { path: company, header: { 'Idempotency-Key': newKey() } },
          body: { seq },
        }),
      ),
  };
}
