// Slovník zpráv streamu rozhovoru řemeslníka s parťákem (#219). Zdroj pravdy je
// `events/conversation.json`; typy tady jsou psané ručně a test `conversation.test.ts` hlídá,
// že se se schématem nerozešly.
import type { ModelEvent } from './events.ts';

/**
 * Jádro tahu vrátilo modelu odpověď, jejíž text už odtekl jako `text_delta` (výtka za písmo, nález kontroly
 * částek): aplikace ho má smazat a další `text_delta` téhož tahu začíná novou odpověď (#1727). Starší aplikace
 * druh přeskočí.
 */
export type ConversationTextRetracted = { type: 'text_retracted' };

/**
 * Události, které stream rozhovoru do aplikace posílá: `text_delta`, `done` a `error` ze slovníku
 * modelu, `thinking_delta`, text volání modelu, které skončilo voláním nástroje (#705; model ho
 * nezná, pozná ho až relé podle konce volání), a stažení textu odpovědi (`text_retracted`).
 */
export type ConversationTurnEvent =
  | Extract<ModelEvent, { type: 'text_delta' | 'done' | 'error' }>
  | { type: 'thinking_delta'; text: string }
  | ConversationTextRetracted;

export type ConversationStreamMessage =
  // Průběh odpovědi parťáka v tahu; celá odpověď pak přijde jako záznam rozhovoru.
  | { type: 'turn_event'; turn_id: string; event: ConversationTurnEvent }
  // Do rozhovoru přibyl záznam: aplikace si ho dočte po kurzoru `seq`.
  | { type: 'entry_added'; seq: number }
  // Vznikl návrh mimo rozhovor: aplikace si obnoví výpis návrhů (`GET /companies/{company}/proposals`).
  | { type: 'proposal_raised' }
  // Výmaz člověka smazal obsah záznamů (#1569): aplikace načte rozhovor i výpis návrhů znovu.
  | { type: 'entries_erased' }
  // Karta žádá o podpis zařízení (#1810): aplikace nabídne Face ID pro kartu `proposal_id`, žádost čte z výpisu návrhů.
  | { type: 'signature_requested'; proposal_id: string };

export type ConversationStreamMessageType = ConversationStreamMessage['type'];
