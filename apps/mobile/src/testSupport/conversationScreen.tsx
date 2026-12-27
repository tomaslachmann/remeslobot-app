import { QueryClientProvider } from '@tanstack/react-query';
import { act } from 'react';
import type { TestInstance } from 'test-renderer';
import { ConversationScreen } from '@/conversation/ConversationScreen';
import type { ConversationDay, ConversationEntry } from '@/conversation/conversationSource';
import { createQueryClient } from '@/query/createQueryClient';
import type { Recorded } from './fakeServer';
import { fakeServices } from './fakeServices';
import { byLabel, byType, renderNative, tap } from './renderNative';
import { provideServices } from './servicesMock';

export const COMPANY = 'firma-1';
export const DAY_PATH = `/companies/${COMPANY}/conversation/day`;
export const ENTRIES_PATH = `/companies/${COMPANY}/conversation/entries`;
export const MESSAGES_PATH = `/companies/${COMPANY}/conversation/messages/`;
export const SEEN_PATH = `/companies/${COMPANY}/conversation/seen`;
export const PROPOSALS_PATH = `/companies/${COMPANY}/proposals`;

export const entry = (seq: number, author: ConversationEntry['author'], text: string | null, turn: string | null = null): ConversationEntry => ({
  id: `entry-${seq}`,
  kind: 'text',
  author,
  seq,
  date: '2026-11-06',
  created_at: '2026-11-06T09:00:00Z',
  text,
  block: null,
  proposal_id: null,
  step_id: null,
  turn_id: turn,
  thinking: null,
});

export const page = (entries: ConversationEntry[], overrides: Partial<ConversationDay> = {}): ConversationDay => ({
  date: '2026-11-06',
  entries,
  previous_day: null,
  changes: { seen_seq: null, seen_on: null, things: 0, waiting: 0, sentence: 'Od včera se nic nezměnilo.' },
  superseded_proposals: [],
  decided_proposals: [], absence: null,
  ...overrides,
});

type Answer = { status: number; body?: unknown } | 'network';
type Handler = (request: Recorded) => Answer | Promise<Answer>;

export const settle = async () => {
  for (let round = 0; round < 6; round++) await act(async () => new Promise((resolve) => setTimeout(resolve, 0)));
};

/**
 * Otevře obrazovku rozhovoru nad falešným serverem a falešným streamem. `proposals`: odpověď na
 * seznam otevřených návrhů; ostatní testy obrazovky návrhy neřeší, seznam je prázdný.
 * `prepare` upraví telefon ještě před otevřením.
 */
export async function open(handler: Handler, proposals: Handler = () => ({ status: 200, body: { proposals: [] } }), options?: { retryInterruptedWrites: boolean }, prepare: (fake: ReturnType<typeof fakeServices>) => void = () => undefined) {
  const fake = fakeServices((request) => (request.method === 'GET' && request.path === PROPOSALS_PATH ? proposals(request) : handler(request)), options);
  prepare(fake);
  provideServices(fake.services);
  const client = createQueryClient();
  const screen = await renderNative(
    <QueryClientProvider client={client}>
      <ConversationScreen userId="user-1" companyId={COMPANY} />
    </QueryClientProvider>,
  );
  await settle();

  return { ...fake, screen, client };
}

export const typeAndSend = async (screen: TestInstance, text: string) => {
  await act(async () => byType(screen, 'TextInput')[0]?.props.onChangeText(text));
  await tap(byLabel(screen, 'Odeslat'));
  await settle();
};

export const requests = (server: { requests: Recorded[] }, method: string, path: string) =>
  server.requests.filter((request) => request.method === method && request.path.startsWith(path));

/** Co Bára říká, jak to slyší čtečka: věta se na obrazovce objevuje po slovech. */
export const said = (screen: TestInstance): string[] =>
  screen
    .queryAll((node) => typeof node.props.accessibilityLabel === 'string' && node.props.accessibilityLabel.startsWith('Bára: '))
    .map((node) => node.props.accessibilityLabel.slice('Bára: '.length));
