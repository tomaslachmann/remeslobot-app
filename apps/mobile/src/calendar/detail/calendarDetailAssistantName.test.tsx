import { QueryClientProvider } from '@tanstack/react-query';
import type { ReactElement } from 'react';
import type { TestInstance } from 'test-renderer';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { BlockView } from '@/conversation/blocks/conversationBlocks';
import { blockSamples, sampleToday } from '@/conversation/blocks/stories/blockSamples';
import type { OpenProposal } from '@/conversation/proposals/proposalModule';
import { createQueryClient } from '@/query/createQueryClient';
import { settle } from '@/testSupport/conversationScreen';
import type { Me } from '@/session/Session';
import { SessionAssistant } from '@/session/assistant/SessionAssistant';
import { me, tomasAssistant as tomas } from '@/testSupport/fakeServer';
import { fakeServices } from '@/testSupport/fakeServices';
import { nativeSystem, resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, renderNative, tap, textsOf, unmountAll } from '@/testSupport/renderNative';
import { provideServices } from '@/testSupport/servicesMock';
import { CalendarDetailScreen } from './CalendarDetailScreen';
import type { AppointmentData } from './kinds/appointment/appointmentContent';
import { agreedAppointment, waitingAppointment } from './kinds/appointment/appointmentFixtures';
import { ANSWERED, OTHER, PROPOSALS, request } from './kinds/appointment/decisions/decisionsHarness';
import type { WindowData } from './kinds/window/windowContent';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

/* Detail kalendáře firmy, jejíž parťák není Bára (#457, díl B2): věty dole, kdo čas navrhl a „Jiný čas“. */

beforeEach(resetNativeSystem);
afterEach(unmountAll);

const freeWindow: WindowData = { starts_at: '2026-11-03T11:00:00+01:00', ends_at: '2026-11-03T17:00:00+01:00', available: true, offered_to_customers: true, proposals: [] };

type Assistant = Me['companies'][number]['assistant'];
const [company] = me.companies;
const bara = company!.assistant;
const COMPANY = company!.id;

/** Obsah, jak ho vidí přihlášený řemeslník firmy s parťákem `assistant`, nad serverem, který drží termín (nebo okno) a otevřené karty. */
async function render(element: ReactElement, assistant: Assistant, body: AppointmentData | WindowData = agreedAppointment, cards: OpenProposal[] = []) {
  const { services } = fakeServices(({ method, path }) => {
    if (path === '/me') return { status: 200, body: { ...me, companies: [{ ...company, assistant }] } };
    if (path === PROPOSALS) return { status: 200, body: { proposals: cards } };
    if (method === 'POST' && path.startsWith(PROPOSALS)) return ANSWERED;

    return { status: 200, body };
  });
  provideServices(services);
  await services.session.signedIn('t-1');
  const screen = await renderNative(
    <QueryClientProvider client={createQueryClient()}>
      <SessionAssistant>{element}</SessionAssistant>
    </QueryClientProvider>,
  );
  await settle();

  return screen;
}

const appointment = (data: AppointmentData, assistant: Assistant = tomas, cards: OpenProposal[] = []) =>
  render(<CalendarDetailScreen companyId={COMPANY} kind="appointment" params={{ id: 'a-1' }} />, assistant, data, cards);
const window = (assistant: Assistant) =>
  render(<CalendarDetailScreen companyId={COMPANY} kind="window" params={{ starts_at: freeWindow.starts_at, ends_at: freeWindow.ends_at }} />, assistant, freeWindow);

/** Všechno, co detail napíše a co přečte čtečka (popisky i nápovědy). */
const shownAndHeard = (screen: TestInstance): string[] => [
  ...textsOf(screen),
  ...screen.queryAll((node) => typeof node.props.accessibilityLabel === 'string').map((node) => String(node.props.accessibilityLabel)),
  ...screen.queryAll((node) => typeof node.props.accessibilityHint === 'string').map((node) => String(node.props.accessibilityHint)),
];
const namingBara = (all: readonly string[]) => all.filter((text) => text.includes('Bár') || text.includes('Bář'));

it('věta dole posílá s termínem za Tomášem, ať čeká na kohokoli', async () => {
  const agreed = shownAndHeard(await appointment(agreedAppointment));
  const waitingForCustomer = shownAndHeard(await appointment({ ...agreedAppointment, state: 'awaiting_customer', proposed_by: 'assistant' }));
  const waitingForTradesman = shownAndHeard(await appointment(waitingAppointment));

  expect(agreed).toContain('Posunout nebo zrušit? Řekni to Tomášovi.');
  expect(waitingForCustomer).toEqual(expect.arrayContaining(['Navrhl Tomáš', 'Mám ho popohnat? Řekni Tomášovi.']));
  expect(waitingForTradesman).toContain('Řekni Tomášovi, co jí má napsat.');
  expect(namingBara([...agreed, ...waitingForCustomer, ...waitingForTradesman])).toEqual([]);
});

it('„Jiný čas“ říká čtečce i po odeslání, že čas vybere Tomáš', async () => {
  const screen = await appointment(waitingAppointment, tomas, [request('p-1')]);
  const before = shownAndHeard(screen);
  await tap(buttonNamed(screen, OTHER));
  await settle();
  const after = shownAndHeard(screen);

  expect(before).toEqual(expect.arrayContaining(['Tomáš vybere jiný čas a dá ti ho v rozhovoru k potvrzení', 'Nebo řekni Tomášovi, co jí má napsat.']));
  expect(after).toContain('Předáno Tomášovi. Jiný čas ti dá v rozhovoru k potvrzení.');
  expect(nativeSystem.announcements).toEqual(['Předáno Tomášovi. Jiný čas ti dá v rozhovoru k potvrzení.']);
  expect(namingBara([...before, ...after])).toEqual([]);
});

it('volné okno posílá s časem za Tomášem', async () => {
  const all = shownAndHeard(await window(tomas));

  expect(all).toContain('Nebo řekni Tomášovi, co s ním.');
  expect(namingBara(all)).toEqual([]);
});

it('„Shrň mi den“ říká čtečce, že prosba jde Tomášovi', async () => {
  const screen = await render(<BlockView block={blockSamples.week} today={sampleToday} openSection={vi.fn()} openPerson={vi.fn()} sendText={vi.fn(() => Promise.resolve(true))} busy={false} openDetail={vi.fn()} />, tomas);
  await tap(buttonNamed(screen, /^čtvrtek 29\. října/));

  expect(buttonNamed(screen, 'Shrň mi den, čtvrtek 29. října')?.props.accessibilityHint).toBe('Pošle Tomášovi prosbu o shrnutí toho dne');
});

it('firma s Bárou vidí detail kalendáře beze změny', async () => {
  expect(shownAndHeard(await appointment(agreedAppointment, bara))).toContain('Posunout nebo zrušit? Řekni to Báře.');
  expect(shownAndHeard(await appointment({ ...agreedAppointment, state: 'awaiting_customer', proposed_by: 'assistant' }, bara))).toEqual(expect.arrayContaining(['Navrhla Bára', 'Mám ho popohnat? Řekni Báře.']));
  expect(shownAndHeard(await window(bara))).toContain('Nebo řekni Báře, co s ním.');
});
