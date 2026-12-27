/** `POST /internal/phone/calls/{call_id}/tools/{name}` (`phone/call-tool.json`). */
export type CallToolRequest = { tool_call_id: string; utterance_seq: number; input: Record<string, unknown> };

export const TOOL_DECISIONS = ['executed', 'proposed', 'rejected'] as const;

export type CallToolResponse = {
  text: string;
  is_error: boolean;
  /** `null` = nástroj se nespustil. */
  decision: (typeof TOOL_DECISIONS)[number] | null;
  backend_ms?: number;
};
