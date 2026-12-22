import { QueryClientProvider } from '@tanstack/react-query';
import { act } from 'react';
import type { TestInstance } from 'test-renderer';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { ConversationScreen } from '@/conversation/ConversationScreen';
import { createQueryClient } from '@/query/createQueryClient';
import type { Me } from '@/session/Session';
import { SessionAssistant } from '@/session/assistant/SessionAssistant';
import { entry, page, settle } from '@/testSupport/conversationScreen';
import { me } from '@/testSupport/fakeServer';
import { fakeServices } from '@/testSupport/fakeServices';
import { resetNativeSystem } from '@/testSupport/nativeMock';
import { renderNative, textsOf, unmountAll } from '@/testSupport/renderNative';
import { provideServices } from '@/testSupport/servicesMock';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

beforeEach(() => resetNativeSystem());
afterEach(unmountAll);

const [company] = me.companies;
/** Dvojice Tomáš, jak ji posílá API (`AssistantPair`): mužský rod a psané tvary jména. */
const tomas = {
  name: 'Tomáš',
  gender: 'male' as const,
  forms: { genitive: 'Tomáše', dative: 'Tomášovi', accusative: 'Tomáše', instrumental: 'Tomášem', possessive_plural: 'Tomášovy' },
  sample_url: null,
};
const withAssistant = (assistant: Me['companies'][number]['assistant']) => ({ ...me, companies: [{ ...company, assistant }] });

const TURN = 'turn-1';
const greeting = entry(1, 'assistant', 'Dobré ráno.');
const answer = { ...entry(2, 'assistant', 'Zítra máš volno.', TURN), thinking: { text: 'Mrknu do kalendáře.', duration_ms: 4_000 } };

/** Rozhovor přihlášeného řemeslníka pod zdrojem parťáka, jak ho skládá aplikace; `served.me` je, co právě vrací `/me`. */
async function open(first: ReturnType<typeof withAssistant>) {
  const served = { me: first };
  const fake = fakeServices((request) => {
    if (request.path === '/me') return { status: 200, body: served.me };
    if (request.path.endsWith('/proposals')) return { status: 200, body: { proposals: [] } };
    if (request.path.endsWith('/conversation/entries')) return { status: 200, body: { entries: [] } };

    return { status: 200, body: page([greeting, answer], { changes: null }) };
  });
  provideServices(fake.services);
  await fake.services.session.signedIn('t-1');
  const screen = await renderNative(
    <QueryClientProvider client={createQueryClient()}>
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
