import { act } from 'react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { entry, open, page, settle } from '@/testSupport/conversationScreen';
import { me } from '@/testSupport/fakeServer';
import { nativeSystem, resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, tap, unmountAll } from '@/testSupport/renderNative';
import { deletionTexts as texts } from './deletionTexts';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);
vi.mock('@/services/ServicesContext', async () => (await import('@/testSupport/servicesMock')).servicesContextMock);

/* Obnovení účtu z rozhovoru (#1628): karta, kterou založí až ťuknutí na pruhu. */

beforeEach(() => resetNativeSystem());
afterEach(unmountAll);

const restoreCard = {
  id: 'p-restore',
  type: 'approval',
  status: 'pending',
  free_text_field: null,
  requires_signature: false,
  created_at: '2026-11-06T08:00:00Z',
  room_id: null,
  turn_id: null,
  appointments: [],
  payload: { text: 'Obnovit účet?', command: { type: 'restore_account', input: { erase_at: '2027-01-22T12:00:00Z' } } },
  answer_options: [{ decision: 'approve' }, { decision: 'decline' }],
};

it('ke kartě, která v rozhovoru teprve přibude, sjede', async () => {
  let raised = false;
  const { screen, services } = await open(
    (request) => {
      if (request.path === '/me') return { status: 200, body: { ...me, erase_at: '2027-01-22T12:00:00Z' } };
      if (request.method === 'POST') {
        raised = true;

        return { status: 200, body: { proposal_id: restoreCard.id } };
      }

      return { status: 200, body: page([entry(1, 'tradesman', 'Ahoj')], { changes: null }) };
    },
    () => ({ status: 200, body: { proposals: raised ? [restoreCard] : [] } }),
  );
  await act(async () => services.session.signedIn('t-1'));
  await settle();
  expect(nativeSystem.scrollsToIndex).toEqual([]);

  await tap(buttonNamed(screen, texts.restore));
  await settle();

  expect(nativeSystem.scrollsToIndex.length).toBeGreaterThan(0);
});
