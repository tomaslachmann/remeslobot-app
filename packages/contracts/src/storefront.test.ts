import { readFileSync } from 'node:fs';
import { expect, it } from 'vitest';
import type { StorefrontEvent, TurnEvent } from './storefront.ts';

const events = [
  { type: 'typing', active: true },
  { type: 'message', id: 'reply', text: 'Celá zpráva.', cursor: '1:2' },
] satisfies StorefrontEvent[];

const turn = [...events, { type: 'block', entry_id: 'entry' }, { type: 'proposal', proposal_id: 'proposal' }] satisfies TurnEvent[];

it('slovník událostí tahu odpovídá typům', () => {
  const { $defs } = JSON.parse(readFileSync(new URL('../events/turn.json', import.meta.url), 'utf8')) as {
    $defs: Record<string, { required: string[] }>;
  };
  expect(Object.keys($defs).sort()).toEqual(turn.map((event) => event.type).sort());
  for (const event of turn) expect($defs[event.type]?.required.toSorted()).toEqual(Object.keys(event).sort());
});
