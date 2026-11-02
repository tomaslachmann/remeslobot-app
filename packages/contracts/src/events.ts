// Slovník událostí streamu modelu (návrh §1.7). Zdroj pravdy je `events/model.json`; typy tady
// jsou psané ručně a test `events.test.ts` hlídá, že se se schématem nerozešly.

export const STOP_REASONS = ['end_turn', 'tool_call', 'max_tokens', 'refused', 'context_exceeded', 'unknown'] as const;

export type StopReason = (typeof STOP_REASONS)[number];

export type ModelEvent =
  | { type: 'text_delta'; text: string }
  | { type: 'tool_call_start'; tool_call_id: string; index: number; name: string }
  | { type: 'tool_call_delta'; index: number; partial_json: string }
  | { type: 'tool_call_end'; index: number }
  | { type: 'done'; stop_reason: StopReason }
  | { type: 'error'; message: string };

export type ModelEventType = ModelEvent['type'];
