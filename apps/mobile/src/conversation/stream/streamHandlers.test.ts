import { expect, it, vi } from 'vitest';
import type { ConversationEntry } from '@/conversation/conversationSource';
import { handleStreamMessage, type Draft, type StreamContext } from './streamHandlers';

/** Kontext streamu, který si pamatuje koncept a volání; `entries` jsou dnešní záznamy. */
function context(draft: Draft | null, entries: readonly ConversationEntry[] = []) {
  let current = draft;
  const calls = { resumeTurn: vi.fn(), endTurn: vi.fn(), retracted: vi.fn() };
  const stream: StreamContext = {
    catchUp: vi.fn(),
    today: () => entries,
    setDraft: (update) => {
      current = update(current);
    },
    turnSeen: vi.fn(),
    turnHeard: vi.fn(),
    endTurn: calls.endTurn,
    resumeTurn: calls.resumeTurn,
    refreshProposals: vi.fn(),
    reloadConversation: vi.fn(),
    signatureRequested: vi.fn(),
    thinking: { thought: vi.fn(), working: vi.fn(), answer: vi.fn(), failed: vi.fn(), retracted: calls.retracted },
  };

  return { stream, calls, draft: () => current };
}

/** Uložená odpověď tahu; obsluha streamu z ní čte jen autora, tah, text a pořadí. */
const answer = (seq: number, turnId: string) => ({ seq, author: 'assistant', turn_id: turnId, text: 'Zítra máš volno.' }) as ConversationEntry;

const draft: Draft = { turnId: 'turn-1', text: 'Zítra máš вoльно.', afterSeq: 1, closed: true };
const retracted = (turnId: string) => ({ type: 'turn_event', turn_id: turnId, event: { type: 'text_retracted' } }) as const;

it('stažení smaže koncept tahu, konec tahu vrátí a Bára zase pracuje (#1727)', () => {
  const { stream, calls, draft: current } = context(draft);

  handleStreamMessage(retracted('turn-1'), stream);

  expect(current()).toBeNull();
  expect(calls.resumeTurn).toHaveBeenCalledWith('turn-1');
  expect(calls.retracted).toHaveBeenCalledWith('turn-1');
});

it('stažení tahu s uloženou odpovědí jen smaže koncept: platí záznam', () => {
  const { stream, calls, draft: current } = context(draft, [answer(2, 'turn-1')]);

  handleStreamMessage(retracted('turn-1'), stream);

  expect(current()).toBeNull();
  expect(calls.resumeTurn).not.toHaveBeenCalled();
  expect(calls.retracted).not.toHaveBeenCalled();
});

it('stažení jiného tahu koncept nechá', () => {
  const { stream, draft: current } = context(draft);

  handleStreamMessage(retracted('turn-2'), stream);

  expect(current()).toBe(draft);
});
