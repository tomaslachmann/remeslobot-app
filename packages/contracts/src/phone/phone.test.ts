import { createHmac } from 'node:crypto';
import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';
import { TOOL_DECISIONS, type CallToolRequest, type CallToolResponse } from './callTool.ts';
import { END_REASONS, FALLBACK_CAUSES, type EndCallRequest } from './endCall.ts';
import { CALL_VARIANTS, TOOL_EXECUTORS, type AnsweredCall, type DeclinedCall, type OpenCallRequest, type OpenCallResponse } from './openCall.ts';
import { UNPROCESSABLE_CODES, type PhoneError } from './phoneError.ts';
import { REPLY_ORIGINS, type CallerUtterance, type RecordedMessage, type SpokenReply } from './transcript.ts';

/*
 * Typy hlídají příklady ve schématech: tady mají typ a musí se rovnat příkladům ze schématu, které
 * proti schématu ověřuje PHP (`tests/Unit/Voice/PhoneContractTest.php`). `Complete` chce v příkladu i
 * nepovinná pole, takže se ve schématu musí najít každé pole typu.
 */

type Complete<T> = { [K in keyof T]-?: Complete<T[K]> };
type Node = { [key: string]: unknown };
type Definition = { examples?: unknown[]; properties: Record<string, { enum?: unknown[] }> };

const read = (path: string) => JSON.parse(readFileSync(new URL(`../../${path}`, import.meta.url), 'utf8')) as Node;
const FILES = ['common', 'open-call', 'call-tool', 'transcript', 'end-call', 'error'] as const;
const schemas = Object.fromEntries(FILES.map((file) => [file, read(`phone/${file}.json`).$defs as Record<string, Definition>]));
const definition = (file: (typeof FILES)[number], name: string) => {
  const found = schemas[file]?.[name];
  if (!found) throw new Error(`Schéma phone/${file}.json nemá ${name}.`);

  return found;
};

const phrases = {
  opening: 'Dobrý den, tady Bára, AI asistentka firmy Podlahy Novák.',
  bridging: ['Moment, podívám se.'],
  handoff: 'Tohle vám řekne řemeslník sám, napíšu mu to.',
  fallback: { transfer: 'Přepojuji vás.', callback: 'Ozveme se vám.' },
};
const free = { input_tokens: 0, output_tokens: 0, cost_microusd: 0 };

const calls: Complete<OpenCallRequest>[] = [
  { call_id: 'hovor-1', called_number: '+420910123456', caller_number: '+420777123456', started_at: '2026-11-19T13:00:00.000Z' },
  { call_id: 'hovor-2', called_number: '+420910123456', caller_number: null, started_at: '2026-11-19T13:05:00.000Z' },
];
const declined: Complete<DeclinedCall>[] = [{ answer: false, backend_ms: 12 }];
const answered: Complete<AnsweredCall>[] = [
  {
    answer: true,
    variant: 'brain',
    phrases,
    tradesman_phone: '+420603123456',
    session: {
      instructions: 'Jsi Bára a mluvíš v telefonním hovoru.',
      tools: [{
        name: 'create_enquiry',
        description: 'Založí poptávku volajícího.',
        parameters_schema: { type: 'object', properties: { title: { type: 'string' } }, required: ['title'] },
        executed_by: 'backend',
      }],
      repair: {
        unheard: 'Větu „{sentence}“ volající neslyšel, protože: {reason}. Odpověz znovu bez omluvy.',
        heard: 'Věta „{sentence}“ byla chybná, protože: {reason}. Krátce ji oprav.',
      },
      tool_failure: 'Nepodařilo se. Nic neslibuj.',
    },
    backend_ms: 147,
  },
  { answer: true, variant: 'no_brain', phrases, tradesman_phone: null, session: null, backend_ms: 60 },
];
const toolCalls: Complete<CallToolRequest>[] = [
  { tool_call_id: 'volani-1', utterance_seq: 2, input: { title: 'Pokládka podlahy' } },
  { tool_call_id: 'volani-2', utterance_seq: 2, input: {} },
];
const toolResults: Complete<CallToolResponse>[] = [
  { text: 'Poptávka je zapsaná.', is_error: false, decision: 'executed', backend_ms: 44 },
  { text: 'Takový nástroj v hovoru nemáš. Pokračuj bez něj.', is_error: true, decision: null, backend_ms: 3 },
];
const utterances: Complete<CallerUtterance>[] = [
  { seq: 2, text: 'Dobrý den, chtěl bych položit podlahu.', speech_started_at: '2026-11-19T13:00:06.120Z', speech_ended_at: '2026-11-19T13:00:08.480Z' },
];
const replies: Complete<SpokenReply>[] = [
  {
    seq: 5,
    started_at: '2026-11-19T13:00:14.300Z',
    origin: 'brain',
    repairs_seq: 3,
    sentences: [
      { state: 'spoken', text: 'Pardon, udělala jsem chybu.' },
      { state: 'rejected', text: 'Přijedeme zítra.', reason: 'Termín nemá oporu ve výsledku nástroje.', possibly_heard: false },
      { state: 'interrupted', text: '' },
      { state: 'unspoken', text: 'Hodí se vám to?' },
    ],
  },
  { seq: 1, started_at: '2026-11-19T13:00:01.050Z', origin: 'code', repairs_seq: null, sentences: [{ state: 'spoken', text: phrases.opening }] },
];
const recorded: Complete<RecordedMessage>[] = [{ message_id: '0195f3a2-8d10-7a44-8e21-6b7c8d9e0f12', backend_ms: 21 }];
const ends: Complete<EndCallRequest>[] = [
  {
    reason: 'transferred',
    duration_ms: 61500,
    last_seq: 3,
    skipped_seqs: [3],
    undelivered: {
      utterances: [{ seq: 2, text: 'Haló?', speech_started_at: '2026-11-19T13:00:06.120Z', speech_ended_at: '2026-11-19T13:00:06.480Z' }],
      replies: [{ seq: 1, started_at: '2026-11-19T13:00:01.050Z', origin: 'code', repairs_seq: null, sentences: [{ state: 'spoken', text: 'Přepojuji vás.' }] }],
    },
    spend: {
      brain: { input_tokens: 5200, output_tokens: 310, cost_microusd: 41000 },
      judge: { input_tokens: 900, output_tokens: 40, cost_microusd: 1200 },
      speech: { input_tokens: 80, output_tokens: 600, cost_microusd: 3400 },
    },
    fallback: { called_number: '+420910123456', caller_number: '+420777123456', started_at: '2026-11-19T13:00:00.000Z', cause: 'backend' },
  },
  { reason: 'caller_hung_up', duration_ms: 0, last_seq: 0, skipped_seqs: [], undelivered: { utterances: [], replies: [] }, spend: { brain: free, judge: free, speech: free }, fallback: null },
];
const unauthorized: Complete<PhoneError>[] = [{ code: 'invalid_signature', message: 'Podpis požadavku neplatí.' }];
const notFound: Complete<PhoneError>[] = [{ code: 'unknown_call', message: 'Hovor neexistuje.' }];
const unprocessable: Complete<PhoneError>[] = [{ code: 'invalid_request', message: 'Požadavek neodpovídá kontraktu.' }, { code: 'unknown_number', message: 'Volané číslo nepatří žádné firmě.' }];

// Bez `backend_ms`: v typech je nepovinné, ve schématu to hlídá test níže.
const withoutMetrics: (OpenCallResponse | CallToolResponse | RecordedMessage)[] = [
  { answer: false },
  { answer: true, variant: 'no_brain', phrases, tradesman_phone: null, session: null },
  { text: '', is_error: false, decision: null },
  { message_id: '0195f3a2-8d10-7a44-8e21-6b7c8d9e0f12' },
];

/** Všechny objekty schématu s cestou, i vnořené; příklady nejsou schéma. */
function objects(node: unknown, path: string): [string, Node][] {
  if (typeof node !== 'object' || node === null) return [];
  const own: [string, Node][] = (node as Node).type === 'object' ? [[path, node as Node]] : [];

  return [...own, ...Object.entries(node).filter(([key]) => key !== 'examples').flatMap(([key, child]) => objects(child, `${path}.${key}`))];
}

describe('kontrakt telefonu', () => {
  it.each([
    ['open-call', 'request', calls],
    ['open-call', 'declined', declined],
    ['open-call', 'answered', answered],
    ['call-tool', 'request', toolCalls],
    ['call-tool', 'response', toolResults],
    ['transcript', 'utterance', utterances],
    ['transcript', 'reply', replies],
    ['transcript', 'recorded', recorded],
    ['end-call', 'request', ends],
    ['error', 'unauthorized', unauthorized],
    ['error', 'not_found', notFound],
    ['error', 'unprocessable', unprocessable],
  ] as const)('typ odpovídá příkladům schématu: %s %s', (file, name, examples) => {
    expect(definition(file, name).examples).toEqual(examples);
  });

  it('nepovinné je jen backend_ms v odpovědích', () => {
    const optional = objects(schemas, '').flatMap(([path, { properties = {}, required = [], additionalProperties }]) =>
      additionalProperties === false ? Object.keys(properties as Node).filter((name) => !(required as string[]).includes(name)).map((name) => `${path}.${name}`) : []);

    expect(optional.sort()).toEqual([
      '.call-tool.response.backend_ms',
      '.open-call.answered.backend_ms',
      '.open-call.declined.backend_ms',
      '.transcript.recorded.backend_ms',
    ]);
    expect(withoutMetrics.some((response) => 'backend_ms' in response)).toBe(false);
  });

  it('neznámá pole smí mít jen argumenty nástroje a jejich JSON Schema', () => {
    const open = objects(schemas, '').filter(([, { additionalProperties }]) => additionalProperties !== false).map(([path]) => path);

    expect(open.sort()).toEqual([
      '.call-tool.request.properties.input',
      '.open-call.tool.properties.parameters_schema',
      '.open-call.tool.properties.parameters_schema.properties.properties',
    ]);
  });

  it.each([
    ['open-call', 'answered', 'variant', CALL_VARIANTS],
    ['open-call', 'tool', 'executed_by', TOOL_EXECUTORS],
    ['call-tool', 'response', 'decision', [...TOOL_DECISIONS, null]],
    ['transcript', 'reply', 'origin', REPLY_ORIGINS],
    ['end-call', 'request', 'reason', END_REASONS],
    ['end-call', 'fallback', 'cause', FALLBACK_CAUSES],
    ['error', 'unprocessable', 'code', UNPROCESSABLE_CODES],
  ] as const)('výčet odpovídá schématu: %s %s.%s', (file, name, field, values) => {
    expect(definition(file, name).properties[field]?.enum).toEqual([...values]);
  });

  it('podpis požadavku odpovídá vektorům a stejné tělo na jiné cestě má jiný podpis', () => {
    const { secret, vectors } = read('signatures/voice-request.json') as {
      secret: string;
      vectors: { timestamp: string; method: string; path: string; body: string; signature: string }[];
    };

    for (const { timestamp, method, path, body, signature } of vectors) {
      expect(createHmac('sha256', secret).update(`${timestamp}\n${method}\n${path}\n${body}`).digest('hex')).toBe(signature);
    }
    const sameBody = vectors.filter(({ body }) => body === vectors[0]?.body);
    expect(sameBody).toHaveLength(3);
    expect(new Set(sameBody.map(({ signature }) => signature)).size).toBe(3);
  });
});
