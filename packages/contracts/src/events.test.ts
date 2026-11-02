import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';
import { FAILURE_CATEGORIES, STOP_REASONS, type ModelEvent } from './events.ts';

type Definition = { properties: Record<string, { const?: string; enum?: string[] }>; required: string[] };

const schema = JSON.parse(readFileSync(new URL('../events/model.json', import.meta.url), 'utf8')) as {
  $defs: Record<string, Definition>;
};

// Jeden příklad každé události; `satisfies` hlídá typy, test hlídá schéma.
const examples = [
  { type: 'text_delta', text: 'Dobrý den' },
  { type: 'tool_call_start', tool_call_id: 'call_1', index: 2, name: 'preda_remeslnikovi' },
  { type: 'tool_call_delta', index: 2, partial_json: '{"shrnuti":' },
  { type: 'tool_call_end', index: 2 },
  { type: 'done', stop_reason: 'tool_call' },
  { type: 'error', category: 'provider', message: 'Model teď neodpověděl.' },
] as const satisfies readonly ModelEvent[];

describe('slovník událostí modelu', () => {
  it('typy odpovídají schématu: stejné události a stejná pole', () => {
    expect(Object.keys(schema.$defs).sort()).toEqual(examples.map((event) => event.type).sort());

    for (const event of examples) {
      const definition = schema.$defs[event.type];
      expect(definition?.properties.type?.const).toBe(event.type);
      expect([...(definition?.required ?? [])].sort()).toEqual(Object.keys(event).sort());
    }
  });

  it('důvody zastavení odpovídají schématu', () => {
    expect(schema.$defs.done?.properties.stop_reason?.enum).toEqual([...STOP_REASONS]);
  });

  it('kategorie selhání odpovídají schématu', () => {
    expect(schema.$defs.error?.properties.category?.enum).toEqual([...FAILURE_CATEGORIES]);
  });
});
