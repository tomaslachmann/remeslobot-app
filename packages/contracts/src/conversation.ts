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
  | { type: 'entry_added'; seq: number }
  // Vznikl návrh mimo rozhovor: aplikace si obnoví výpis návrhů (`GET /companies/{company}/proposals`).
  | { type: 'proposal_raised' };

export type ConversationStreamMessageType = ConversationStreamMessage['type'];

/** TODO(#171): gateway přejde na `ConversationStreamMessage` a tenhle název zmizí. */
export type ConversationRelayMessage = ConversationStreamMessage;
