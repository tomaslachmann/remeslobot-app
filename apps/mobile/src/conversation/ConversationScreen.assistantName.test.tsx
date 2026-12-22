import { onlineManager, QueryClientProvider } from '@tanstack/react-query';
import { act } from 'react';
import type { TestInstance } from 'test-renderer';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { blockSamples } from '@/conversation/blocks/stories/blockSamples';
import { ConversationScreen } from '@/conversation/ConversationScreen';
import type { ConversationDay, ConversationEntry } from '@/conversation/conversationSource';
import type { OpenProposal, ProposalAnswer } from '@/conversation/proposals/proposalModule';
import { invoiceProposal } from '@/conversation/proposals/stories/proposalSamples';
import { createQueryClient } from '@/query/createQueryClient';
import type { Me } from '@/session/Session';
import { SessionAssistant } from '@/session/assistant/SessionAssistant';
import { useMeRefresh } from '@/session/useMeRefresh';
import { entry, page, settle } from '@/testSupport/conversationScreen';
import { me, tomasAssistant as tomas } from '@/testSupport/fakeServer';
import { fakeServices } from '@/testSupport/fakeServices';
import { nativeSystem, resetNativeSystem } from '@/testSupport/nativeMock';
import { renderNative, textsOf, unmountAll } from '@/testSupport/renderNative';
import { provideServices } from '@/testSupport/servicesMock';
import { motion } from '@/ui/theme';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

beforeEach(() => resetNativeSystem());
afterEach(async () => {
  await unmountAll();
  onlineManager.setOnline(true);
});

const [company] = me.companies;
const withAssistant = (assistant: Me['companies'][number]['assistant']) => ({ ...me, companies: [{ ...company, assistant }] });

const TURN = 'turn-1';
const greeting = entry(1, 'assistant', 'Dobré ráno.');
const answer = { ...entry(2, 'assistant', 'Zítra máš volno.', TURN), thinking: { text: 'Mrknu do kalendáře.', duration_ms: 4_000 } };

/** Načítání `/me` po návratu signálu a do popředí, v aplikaci ho zavěšuje kořenový navigátor. */
function MeRefresh() {
  useMeRefresh();

  return null;
}

type Served = { readonly entries?: ConversationEntry[]; readonly proposals?: OpenProposal[]; readonly absence?: ConversationDay['absence'] };

/** Rozhovor přihlášeného řemeslníka pod zdrojem parťáka, jak ho skládá aplikace; `served.me` je, co právě vrací `/me`. */
async function open(first: ReturnType<typeof withAssistant>, { entries = [greeting, answer], proposals = [], absence = null }: Served = {}) {
  const served = { me: first };
  const fake = fakeServices((request) => {
    if (request.path === '/me') return { status: 200, body: served.me };
    if (request.path.endsWith('/proposals')) return { status: 200, body: { proposals } };
    if (request.path.endsWith('/conversation/entries')) return { status: 200, body: { entries: [] } };

    return { status: 200, body: page(entries, { changes: null, absence }) };
  });
  provideServices(fake.services);
  await fake.services.session.signedIn('t-1');
  const screen = await renderNative(
    <QueryClientProvider client={createQueryClient()}>
      <MeRefresh />
      <SessionAssistant>
        <ConversationScreen userId={me.id} companyId={company.id} />
      </SessionAssistant>
    </QueryClientProvider>,
  );
  await settle();

  return { ...fake, screen, served };
}

const labelled = (screen: TestInstance) => screen.queryAll((node) => typeof node.props.accessibilityLabel === 'string');
/** Všechno, co je na obrazovce napsané a co má popisek pro čtečku. */
const shownAndHeard = (screen: TestInstance) => [...textsOf(screen), ...labelled(screen).map((node) => String(node.props.accessibilityLabel))];
const hintOf = (screen: TestInstance, label: string) => labelled(screen).find((node) => node.props.accessibilityLabel === label)?.props.accessibilityHint;

it('firma s parťákem Tomáš má v rozhovoru jeho jméno a slovesa v mužském rodě, „Bára“ ani ženský rod nikde (#457)', async () => {
  const { screen } = await open(withAssistant(tomas));
  const all = shownAndHeard(screen);

  expect(textsOf(screen)).toContain('Tomáš');
  expect(all).toContain('Tomáš, mlčí');
  expect(all).toContain('Zeptej se Tomáše…');
  expect(all).toContain('Tomáš: Dobré ráno.');
  expect(all).toContain('Přemýšlel 4 s');
  expect(hintOf(screen, 'Přemýšlel 4 s')).toBe('Ukáže, nad čím přemýšlel.');
  expect(all.filter((text) => text.includes('Bár') || text.includes('Přemýšlela'))).toEqual([]);
});

it('výchozí firma vidí rozhovor beze změny: Bára a ženský rod', async () => {
  const { screen } = await open(me);
  const all = shownAndHeard(screen);

  expect(textsOf(screen)).toContain('Bára');
  expect(all).toContain('Bára, mlčí');
  expect(all).toContain('Bára: Dobré ráno.');
  expect(all).toContain('Přemýšlela 4 s');
  expect(hintOf(screen, 'Přemýšlela 4 s')).toBe('Ukáže, nad čím přemýšlela.');
});

it('když si parťák ve svém tahu změní jméno, rozhovor ho po konci tahu ukáže bez restartu', async () => {
  const { screen, socket, server, served } = await open(me);
  const asked = () => server.requests.filter((request) => request.path === '/me').length;
  const before = asked();
  served.me = withAssistant(tomas);

  await act(async () => socket.emit({ type: 'turn_event', turn_id: 'turn-2', event: { type: 'text_delta', text: 'Od teď jsem Tomáš.' } as never }));
  await act(async () => socket.emit({ type: 'turn_event', turn_id: 'turn-2', event: { type: 'done', stop_reason: 'end_turn' } as never }));
  await settle();

  expect(asked()).toBe(before + 1);
  expect(textsOf(screen)).toContain('Tomáš');
  expect(textsOf(screen)).not.toContain('Bára');
});

const weekCard: ConversationEntry = { ...entry(3, 'assistant', null), kind: 'block', block: blockSamples.learnedWeek };

const limit: OpenProposal = {
  id: 'p-limit', type: 'question', status: 'pending', appointments: [], free_text_field: 'text', requires_signature: false, created_at: '2026-11-06T09:00:00Z', room_id: null, turn_id: null,
  payload: { kind: 'initiated_limit', local_date: '2026-11-06', limit: 3, withdrawal: { message_id: 'm-1', attempt: 1 } },
  answer_options: [{ option: 'send_anyway' }],
};

/** Faktura, která po schválení neodejde, protože zákazník zprávy odmítá. */
function refusedInvoice(): OpenProposal {
  const invoice = invoiceProposal();
  const input = invoice.payload.command.input as ProposalAnswer;
  const preview = { ...(input.preview as ProposalAnswer), unsent: 'customer_refused' };

  return { ...invoice, payload: { ...invoice.payload, command: { type: 'issue_invoice', input: { ...input, channel: null, preview } } } };
}

/** Den návratu 7. 11.: dnes (6. 11.) je řemeslník pryč. */
const away: ConversationDay['absence'] = { id: 'absence-1', first_day: '2026-11-04', return_date: '2026-11-07' };

it('karty, týdenní shrnutí a nepřítomnost mluví u firmy s Tomášem jeho jménem a rodem (#457)', async () => {
  const { screen } = await open(withAssistant(tomas), { entries: [greeting, weekCard], proposals: [limit, refusedInvoice()], absence: away });
  const all = shownAndHeard(screen);
  const hints = labelled(screen).map((node) => String(node.props.accessibilityHint));

  expect(all).toContain('Tento týden jsem se naučil');
  expect(all).toContain('Všechno, co jsem se naučil, je v Dohodách');
  expect(all).toContain('Neodejde: zákazník nechce zprávy od Tomáše');
  expect(all.some((text) => text.includes('plný, další jsem neposlal.'))).toBe(true);
  expect(hints).toContain('Pošle Tomášovi zprávu, že jsi zpátky.');
  expect([...all, ...hints].filter((text) => /Bár|Báře|naučila|neposlala/.test(text))).toEqual([]);
});

it('parťák Tomáš přemýšlí pod svým jménem, na obrazovce i pro čtečku', async () => {
  const question = entry(2, 'tradesman', 'Co mám zítra?');
  const { screen, socket } = await open(withAssistant(tomas), { entries: [greeting, question] });

  await act(async () => socket.emit({ type: 'turn_event', turn_id: 'turn-2', event: { type: 'thinking_delta', text: 'Mrknu.' } as never }));
  await act(async () => new Promise((resolve) => setTimeout(resolve, motion.thinking.appearAfter + 100)));

  expect(textsOf(screen)).toContain('Tomáš přemýšlí');
  expect(nativeSystem.announcements).toContain('Tomáš přemýšlí');
});

it('konec tahu bez signálu: /me se nevolá, po návratu signálu se načte jednou a ukáže nové jméno', async () => {
  const { screen, socket, server, served } = await open(me);
  const asked = () => server.requests.filter((request) => request.path === '/me').length;
  const before = asked();
  served.me = withAssistant(tomas);
  await act(async () => onlineManager.setOnline(false));

  await act(async () => socket.emit({ type: 'turn_event', turn_id: 'turn-2', event: { type: 'done', stop_reason: 'end_turn' } as never }));
  await settle();
  expect(asked()).toBe(before);

  await act(async () => onlineManager.setOnline(true));
  await settle();

  expect(asked()).toBe(before + 1);
  expect(textsOf(screen)).toContain('Tomáš');
});
