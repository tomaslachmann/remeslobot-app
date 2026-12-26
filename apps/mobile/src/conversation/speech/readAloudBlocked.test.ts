import { expect, it } from 'vitest';
import type { ConversationDay, ConversationEntry } from '@/conversation/conversationSource';
import { readAloudBlocked } from './readAloudBlocked';

const entry = (seq: number): ConversationEntry => ({
  id: `entry-${seq}`, kind: 'text', author: 'tradesman', seq, date: '2026-11-06', created_at: '2026-11-06T09:00:00Z', text: 'Díky.',
  block: null, proposal_id: null, step_id: null, turn_id: null, thinking: null,
});
const page = (entries: ConversationEntry[]): ConversationDay => ({
  date: '2026-11-06', entries, previous_day: null, changes: null, superseded_proposals: [], decided_proposals: [], absence: null,
});
const reply = (seq: number, reason?: string): ConversationEntry => ({ ...entry(seq), author: 'assistant', read_aloud: true, ...(reason === undefined ? {} : { read_aloud_blocked: reason }) });

it.each([
  ['nová odpověď nese strop, starší v telefonu ještě ne', [page([reply(1), reply(2, 'strop')])], 'strop'],
  ['nová odpověď už strop nenese', [page([reply(1, 'strop'), reply(2)])], undefined],
  ['po poslední odpovědi psal řemeslník', [page([reply(1, 'strop'), entry(2)])], 'strop'],
  ['dnešek bez odpovědi: rozhodne nejbližší starší den', [page([]), page([reply(3, 'strop')]), page([reply(1)])], 'strop'],
  ['žádná odpověď ke čtení', [page([entry(1)])], undefined],
])('jestli jde číst, říká nejnovější odpověď: %s', (_what, pages, expected) => {
  expect(readAloudBlocked(pages)).toBe(expected);
});
