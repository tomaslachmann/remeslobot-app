import {
  TOOL_DECISIONS, TOOL_EXECUTORS, UNPROCESSABLE_CODES,
  type AnsweredCall, type CallPhrases, type CallToolResponse, type DeclinedCall, type OpenCallResponse, type PhoneError,
  type RecordedMessage, type SessionConfig, type SessionTool,
} from '@remeslobot/contracts';
import { count, either, flag, list, matching, object, oneOf, optional, record, text, type Shape } from './shape.ts';

/* Tvary odpovědí podle `packages/contracts/phone/*.json`; shodu s příklady, výčty, vzory a mezemi schémat hlídá test. */

export const PATTERNS = {
  toolName: /^[a-z][a-z0-9_]{0,63}$/,
  callId: /^[A-Za-z0-9_-]{1,255}$/,
  phone: /^\+[1-9][0-9]{6,14}$/,
};

export const toolName = matching(PATTERNS.toolName);
export const callId = matching(PATTERNS.callId);
const filled = matching(/[^]/);
const phone = matching(PATTERNS.phone);
const uuid = matching(/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/i);
const repairInstruction = matching(/\{sentence\}/, /\{reason\}/);
const backend_ms = optional(count);

const parametersSchema: Shape<SessionTool['parameters_schema']> = (value): value is SessionTool['parameters_schema'] =>
  record(value) && value.type === 'object' && optional(record)(value.properties);

const session = object<SessionConfig>({
  instructions: filled,
  tools: list(object<SessionTool>({
    name: toolName, description: filled, parameters_schema: parametersSchema, executed_by: oneOf(...TOOL_EXECUTORS),
  })),
  repair: object<SessionConfig['repair']>({ unheard: repairInstruction, heard: repairInstruction }),
  tool_failure: filled,
});

const answered = {
  answer: oneOf(true),
  phrases: object<CallPhrases>({
    opening: filled,
    bridging: list(filled, 1),
    handoff: filled,
    fallback: object<CallPhrases['fallback']>({ transfer: filled, callback: filled }),
  }),
  tradesman_phone: either(phone, oneOf(null)),
  backend_ms,
};

export const openCallResponse: Shape<OpenCallResponse> = either(
  object<DeclinedCall>({ answer: oneOf(false), backend_ms }),
  either(
    object<Extract<AnsweredCall, { session: SessionConfig }>>({ ...answered, variant: oneOf('brain', 'record_only'), session }),
    object<Extract<AnsweredCall, { session: null }>>({ ...answered, variant: oneOf('no_brain'), session: oneOf(null) }),
  ),
);

export const callToolResponse = object<CallToolResponse>({ text, is_error: flag, decision: oneOf(...TOOL_DECISIONS, null), backend_ms });

export const recordedMessage = object<RecordedMessage>({ message_id: uuid, backend_ms });

export const phoneError = object<PhoneError>({ code: oneOf('invalid_signature', 'unknown_call', ...UNPROCESSABLE_CODES), message: text });

/** `/end` odpovídá 204 bez těla. */
export const noContent = oneOf(undefined);
