// Slovník zpráv streamu rozhovoru řemeslníka s parťákem (#219). Zdroj pravdy je
// `events/conversation.json`; typy tady jsou psané ručně a test `conversation.test.ts` hlídá,
// že se se schématem nerozešly.
import type { ModelEvent } from './events.ts';

/**
 * Události, které stream rozhovoru do aplikace posílá: `text_delta`, `done` a `error` ze slovníku
 * modelu a `thinking_delta`, text volání modelu, které skončilo voláním nástroje (#705); model ho
 * nezná, pozná ho až relé podle konce volání.
 */
export type ConversationTurnEvent = Extract<ModelEvent, { type: 'text_delta' | 'done' | 'error' }> | { type: 'thinking_delta'; text: string };

/**
 * Jádro tahu vrátilo modelu odpověď, jejíž text už odtekl jako `text_delta`: aplikace ho má smazat (#1727). Je to
 * událost tahu (`turn_event`) jako ostatní; do `ConversationTurnEvent` ji zařadí mobil s obsluhou, aby jeho
 * typově úplná tabulka obsluh nepadla dřív, než ji obslouží (stará aplikace druh přeskočí).
 * TODO(#1727): sloučit do `ConversationTurnEvent` s obsluhou v mobilu.
 */
export type ConversationTextRetracted = { type: 'text_retracted' };

export type ConversationStreamMessage =
  // Průběh odpovědi parťáka v tahu; celá odpověď pak přijde jako záznam rozhovoru.
  | { type: 'turn_event'; turn_id: string; event: ConversationTurnEvent }
  // Do rozhovoru přibyl záznam: aplikace si ho dočte po kurzoru `seq`.
  | { type: 'entry_added'; seq: number }
  // Vznikl návrh mimo rozhovor: aplikace si obnoví výpis návrhů (`GET /companies/{company}/proposals`).
  | { type: 'proposal_raised' };

export type ConversationStreamMessageType = ConversationStreamMessage['type'];
