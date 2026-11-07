// Slovník zpráv streamu rozhovoru řemeslníka s parťákem (#219). Zdroj pravdy je
// `events/conversation.json`; typy tady jsou psané ručně a test `conversation.test.ts` hlídá,
// že se se schématem nerozešly.
import type { ModelEvent } from './events.ts';

/** Události modelu, které stream rozhovoru do aplikace posílá. */
export type ConversationTurnEvent = Extract<ModelEvent, { type: 'text_delta' | 'done' | 'error' }>;

export type ConversationStreamMessage =
  // Průběh odpovědi parťáka v tahu; celá odpověď pak přijde jako záznam rozhovoru.
  | { type: 'turn_event'; turn_id: string; event: ConversationTurnEvent }
  // Do rozhovoru přibyl záznam: aplikace si ho dočte po kurzoru `seq`.
  | { type: 'entry_added'; seq: number };

export type ConversationStreamMessageType = ConversationStreamMessage['type'];

/**
 * Vznikl návrh mimo rozhovor: aplikace si obnoví výpis návrhů (`GET /companies/{company}/proposals`).
 * Zpráva nenese nic než druh. TODO(#171): přidat do `ConversationStreamMessage` spolu s obsluhou
 * v mobilu; mobil má obsluhu povinnou pro každý druh (`streamHandlers.ts`), proto zatím stranou.
 * Dnešní aplikace zprávu přeskočí jako neznámý druh.
 */
export type ProposalRaisedMessage = { type: 'proposal_raised' };

/** Všechno, co gateway předává aplikacím: celý slovník `events/conversation.json`. */
export type ConversationRelayMessage = ConversationStreamMessage | ProposalRaisedMessage;
