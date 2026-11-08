/** Události tahu. Výloha dostává jen stav psaní a celé doručené zprávy. */
export type StorefrontEvent =
  | { type: 'typing'; active: boolean }
  | { type: 'message'; id: string; text: string; cursor: string };

export type TurnEvent =
  | StorefrontEvent
  | { type: 'block'; entry_id: string }
  | { type: 'proposal'; proposal_id: string };
