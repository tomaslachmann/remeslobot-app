/** `POST /internal/phone/calls` (`phone/open-call.json`). Čísla jsou E.164, časy RFC 3339 v UTC. */
export type OpenCallRequest = {
  call_id: string;
  called_number: string;
  /** `null` = skryté číslo. */
  caller_number: string | null;
  started_at: string;
};

export const TOOL_EXECUTORS = ['backend', 'voice'] as const;

/** Nástroj v kanonickém formátu portu `App\Domain\Ai`; tvar poskytovatele skládá jen adaptér mozku. */
export type SessionTool = {
  name: string;
  description: string;
  /** JSON Schema argumentů. */
  parameters_schema: { type: 'object'; properties?: Record<string, unknown>; [keyword: string]: unknown };
  executed_by: (typeof TOOL_EXECUTORS)[number];
};

export type SessionConfig = {
  instructions: string;
  tools: SessionTool[];
  /** `voice` nahradí `{sentence}` a `{reason}`. */
  repair: { unheard: string; heard: string };
  tool_failure: string;
};

export type CallPhrases = {
  opening: string;
  bridging: string[];
  handoff: string;
  fallback: { transfer: string; callback: string };
};

export const CALL_VARIANTS = ['brain', 'record_only', 'no_brain'] as const;

export type CallVariant = (typeof CALL_VARIANTS)[number];

/** Hovor nepřebírat, volajícímu dál zvoní. */
export type DeclinedCall = { answer: false; backend_ms?: number };

/** `tradesman_phone` je `null`, když řemeslník číslo nemá: přepojit nejde. */
export type AnsweredCall = { answer: true; phrases: CallPhrases; tradesman_phone: string | null; backend_ms?: number } & (
  | { variant: Exclude<CallVariant, 'no_brain'>; session: SessionConfig }
  | { variant: 'no_brain'; session: null }
);

export type OpenCallResponse = DeclinedCall | AnsweredCall;
