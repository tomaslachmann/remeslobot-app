import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { open, page, PROPOSALS_PATH, requests, settle } from '@/testSupport/conversationScreen';
import { resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, textsOf, unmountAll } from '@/testSupport/renderNative';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

beforeEach(() => resetNativeSystem());
afterEach(unmountAll);

/*
 * Oznámení, které jen informuje (`informs_only`, #1825, ADR 0049 zásada 8): zpráva bez tlačítka, nepočítá se mezi
 * čekající a po zobrazení se tiše vezme na vědomí. Karta poptávky (oznámení bez `informs_only`) čeká dál.
 */

const base = { status: 'pending', free_text_field: null, requires_signature: false, created_at: '2026-11-06T09:00:00Z', room_id: null, turn_id: null, appointments: [] };
const notice = (id: string, extra: object = {}) => ({ ...base, id, type: 'notice', payload: { text: `Domluvila jsem termín ${id}.` }, answer_options: [{ acknowledged: true }], ...extra });
const informing = (id: string) => notice(id, { informs_only: true });
const question = { ...base, id: 'p-q', type: 'question', free_text_field: 'text', payload: { kind: 'text', text: 'Napsat Novákové?', options: ['ano', 'ne'] }, answer_options: [{ option: 'ano' }, { option: 'ne' }] };

const ANSWER = (id: string) => `${PROPOSALS_PATH}/${id}/answer`;

/** Rozhovor nad serverem; po odpovědi zmizí z výpisu to, co už server vyřídil. */
function conversation(initial: unknown[]) {
  let shown = initial;

  return open(
    (request) => {
      if (request.method === 'POST') {
        const id = request.path.split('/').at(-2);
        shown = shown.filter((card) => (card as { id: string }).id !== id);

        return { status: 200, body: { proposal_id: id, status: 'answered' } };
      }

      return { status: 200, body: page([], { changes: null }) };
    },
    () => ({ status: 200, body: { proposals: shown } }),
  );
}

it('oznámení, které jen informuje, je zpráva bez tlačítka „Dobře.“', async () => {
  const { screen } = await conversation([informing('p-n1')]);

  expect(textsOf(screen)).toContain('Domluvila jsem termín p-n1.');
  expect(buttonNamed(screen, 'Dobře.')).toBeUndefined();
});

it('po zobrazení se oznámení tiše vezme na vědomí a zpráva v rozhovoru zůstane bez hlášení výsledku', async () => {
  const { screen, server } = await conversation([informing('p-n1')]);
  await settle();

  expect(requests(server, 'POST', ANSWER('p-n1')).map(({ body }) => body)).toEqual([{ answer: { acknowledged: true } }]);
  expect(textsOf(screen)).toContain('Domluvila jsem termín p-n1.');
  expect(textsOf(screen).some((text) => text.includes('Tvoje odpověď') || text.includes('Už vyřízeno'))).toBe(false);
});

it('oznámení se vezme na vědomí jednou, i když se rozhovor překreslí', async () => {
  const { server } = await conversation([informing('p-n1')]);
  await settle();
  await settle();

  expect(requests(server, 'POST', ANSWER('p-n1'))).toHaveLength(1);
});

it('karta poptávky (oznámení bez `informs_only`) čeká dál: má „Dobře.“ a nic se tiše neodesílá', async () => {
  const { screen, server } = await conversation([notice('p-enquiry')]);
  await settle();

  expect(buttonNamed(screen, 'Dobře.')).toBeDefined();
  expect(requests(server, 'POST', ANSWER('p-enquiry'))).toEqual([]);
});

it('otázka vedle oznámení se neodesílá a čeká', async () => {
  const { screen, server } = await conversation([question, informing('p-n1')]);
  await settle();

  expect(buttonNamed(screen, 'ano')).toBeDefined();
  expect(requests(server, 'POST', ANSWER('p-q'))).toEqual([]);
});
