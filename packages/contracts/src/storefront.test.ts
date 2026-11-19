import { readFileSync } from 'node:fs';
import { expect, it } from 'vitest';
import type { StorefrontEvent } from './storefront.ts';

const events = [
  { type: 'typing', active: true },
  { type: 'message', id: 'reply', text: 'Celá zpráva.', cursor: '1:2', author: { kind: 'assistant', name: 'Bára' } },
] satisfies StorefrontEvent[];

it('slovník událostí výlohy odpovídá typům', () => {
  const { $defs } = JSON.parse(readFileSync(new URL('../events/storefront.json', import.meta.url), 'utf8')) as {
    $defs: Record<string, { required: string[] }>;
  };
  expect(Object.keys($defs).sort()).toEqual(events.map((event) => event.type).sort());
  for (const event of events) expect($defs[event.type]?.required.toSorted()).toEqual(Object.keys(event).sort());
});
