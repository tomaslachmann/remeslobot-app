import { onlineManager, QueryClientProvider } from '@tanstack/react-query';
import { act } from 'react';
import type { TestInstance } from 'test-renderer';
import { afterEach, beforeEach, vi } from 'vitest';
import { CalendarDetailScreen } from '@/calendar/detail/CalendarDetailScreen';
import type { OpenProposal, ProposalOf } from '@/conversation/proposals/proposalModule';
import { proposalsKey } from '@/conversation/proposals/proposalSource';
import { createQueryClient } from '@/query/createQueryClient';
import { me, type Recorded } from '@/testSupport/fakeServer';
import { fakeServices } from '@/testSupport/fakeServices';
import { resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, renderNative, tap, touchableOf, unmountAll } from '@/testSupport/renderNative';
import { provideServices } from '@/testSupport/servicesMock';
import type { AppointmentData } from '../appointmentContent';
import { waitingAppointment } from '../appointmentFixtures';

/**
 * Harness rozhodnutí v detailu termínu (#607, #608): obrazovka detailu nad falešným serverem, který drží termín
 * a otevřené karty. Testy si samy nastaví `vi.mock` a zavolají `setUpDecisions`.
 */

export function setUpDecisions(): void {
  beforeEach(() => {
    resetNativeSystem();
    vi.useFakeTimers();
  });
  afterEach(async () => {
    await unmountAll();
    onlineManager.setOnline(true);
    vi.useRealTimers();
  });
}

const COMPANY = me.companies[0]!.id;
export const PROPOSALS = `/companies/${COMPANY}/proposals`;
export const CONFIRM = 'Potvrdit termín';
export const OTHER = 'Jiný čas';
export const ALREADY = { status: 422, body: { code: 'already_decided', message: 'Už vyřízeno.' } };
export const ANSWERED = { status: 200, body: { proposal_id: 'p-1', status: 'answered' } };

export const request = (id: string, appointmentId = 'a-1', options = ['confirm', 'propose', 'decline']): ProposalOf<'question'> => ({
  id,
  type: 'question',
  status: 'pending',
  payload: { kind: 'appointment_request', appointment_id: appointmentId, version: 3 },
  answer_options: options.map((option) => ({ option })),
  free_text_field: 'text',
  requires_signature: false,
  appointments: [],
  created_at: '2026-11-01T09:00:00Z',
  room_id: null,
  turn_id: null,
});

export type Reply = { status: number; body?: unknown } | 'network';

/** Co server právě drží: termín, otevřené karty a jak odpoví na rozhodnutí. */
export type World = { appointment: AppointmentData; cards: OpenProposal[]; answer: (request: Recorded) => Reply | Promise<Reply> };

export const pass = (ms = 20) => act(async () => void (await vi.advanceTimersByTimeAsync(ms)));

export async function open(world: World) {
  const { server, services } = fakeServices((sent) => {
    if (sent.path === '/me') return { status: 200, body: me };
    if (sent.path === PROPOSALS) return { status: 200, body: { proposals: world.cards } };
    if (sent.method === 'POST' && sent.path.startsWith(PROPOSALS)) return world.answer(sent);

    return { status: 200, body: world.appointment };
  });
  provideServices(services);
  await services.session.signedIn('t-1');
  const client = createQueryClient();
  const screen = await renderNative(
    <QueryClientProvider client={client}>
      <CalendarDetailScreen companyId={COMPANY} kind="appointment" params={{ id: 'a-1' }} />
    </QueryClientProvider>,
  );
  await pass();

  const answers = () => server.requests.filter(({ method }) => method === 'POST');
  const reads = () => server.requests.filter(({ path }) => path.includes('/calendar/appointments/')).length;

  const listInvalidated = () => client.getQueryState(proposalsKey(me.id, COMPANY))?.isInvalidated;

  const refreshCards = async () => {
    await act(async () => client.invalidateQueries({ queryKey: proposalsKey(me.id, COMPANY) }));
    await pass();
  };

  return { screen, answers, reads, listInvalidated, refreshCards, lists: () => server.requests.filter(({ path }) => path === PROPOSALS).length };
}

export const world = (changes: Partial<World> = {}): World => ({ appointment: waitingAppointment, cards: [request('p-1')], answer: () => ANSWERED, ...changes });
export const names = (screen: TestInstance) => touchableOf(screen).filter(({ props }) => props.accessibilityRole === 'button').map(({ props }) => props.accessibilityLabel);
export const press = async (screen: TestInstance, label = CONFIRM) => {
  await tap(buttonNamed(screen, label));
  await pass();
};
