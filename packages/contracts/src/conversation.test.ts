import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';
import type { ConversationStreamMessage, ConversationTurnEvent } from './conversation.ts';

type Definition = {
  properties: Record<string, { const?: string; oneOf?: { $ref: string }[] }>;
  required: string[];
};

const schema = JSON.parse(readFileSync(new URL('../events/conversation.json', import.meta.url), 'utf8')) as {
  oneOf: { $ref: string }[];
  $defs: Record<string, Definition>;
};

const refName = (ref: { $ref: string }) => ref.$ref.split('/').pop();

// Jeden příklad každé zprávy a události tahu; `satisfies` hlídá typy, test hlídá schéma.
const messages = [
  { type: 'turn_event', turn_id: 'tah-1', event: { type: 'text_delta', text: 'Zítra máš ' } },
  { type: 'entry_added', seq: 3 },
  { type: 'proposal_raised' },
  { type: 'entries_erased' },
  { type: 'signature_requested', proposal_id: 'karta-1' },
] as const satisfies readonly ConversationStreamMessage[];

const turnEvents = [
  { type: 'thinking_delta', text: 'Mrknu do kalendáře.' },
  { type: 'text_delta', text: 'Zítra máš ' },
  { type: 'done', stop_reason: 'end_turn' },
  { type: 'error', category: 'provider', message: 'Model teď neodpověděl.' },
  { type: 'text_retracted' },
] as const satisfies readonly ConversationTurnEvent[];

describe('slovník streamu rozhovoru', () => {
  it('typy odpovídají schématu: stejné zprávy a stejná pole', () => {
    expect(schema.oneOf.map(refName).sort()).toEqual(messages.map((message) => message.type).sort());

    for (const message of messages) {
      const definition = schema.$defs[message.type];
      expect(definition?.properties.type?.const).toBe(message.type);
      expect([...(definition?.required ?? [])].sort()).toEqual(Object.keys(message).sort());
    }
  });

  it('události tahu jsou přemýšlení, ze slovníku modelu text_delta, done a error a stažení textu', () => {
    const refs = schema.$defs.turn_event?.properties.event?.oneOf?.map(refName);

    expect(refs).toEqual(turnEvents.map((event) => event.type));
  });

  it('přemýšlení má ve slovníku text jako pole', () => {
    const thinking = schema.$defs.thinking_delta;

    expect(thinking?.properties.type?.const).toBe('thinking_delta');
    expect([...(thinking?.required ?? [])].sort()).toEqual(['text', 'type']);
  });
});
