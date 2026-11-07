import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';
import type { ConversationStreamMessage, ConversationTurnEvent } from './conversation.ts';

type Definition = {
  properties: Record<string, { const?: string; oneOf?: { $ref: string }[] }>;
  required: string[];
};

const schema = JSON.parse(readFileSync(new URL('../events/conversation.json', import.meta.url), 'utf8')) as {
  $defs: Record<string, Definition>;
};

// Jeden příklad každé zprávy a události tahu; `satisfies` hlídá typy, test hlídá schéma.
const messages = [
  { type: 'turn_event', turn_id: 'tah-1', event: { type: 'text_delta', text: 'Zítra máš ' } },
  { type: 'entry_added', seq: 3 },
  { type: 'proposal_raised' },
] as const satisfies readonly ConversationStreamMessage[];

const turnEvents = [
  { type: 'text_delta', text: 'Zítra máš ' },
  { type: 'done', stop_reason: 'end_turn' },
  { type: 'error', category: 'provider', message: 'Model teď neodpověděl.' },
] as const satisfies readonly ConversationTurnEvent[];

describe('slovník streamu rozhovoru', () => {
  it('typy odpovídají schématu: stejné zprávy a stejná pole', () => {
    expect(Object.keys(schema.$defs).sort()).toEqual(messages.map((message) => message.type).sort());

    for (const message of messages) {
      const definition = schema.$defs[message.type];
      expect(definition?.properties.type?.const).toBe(message.type);
      expect([...(definition?.required ?? [])].sort()).toEqual(Object.keys(message).sort());
    }
  });

  it('události tahu jsou ze slovníku modelu: text_delta, done a error', () => {
    const refs = schema.$defs.turn_event?.properties.event?.oneOf?.map((ref) => ref.$ref.split('/').pop());

    expect(refs).toEqual(turnEvents.map((event) => event.type));
  });
});
