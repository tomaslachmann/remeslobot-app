import { onlineManager } from '@tanstack/react-query';
import { act } from 'react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { offlineMessage } from '@/connectivity/offlineTexts';
import { resetNativeSystem } from '@/testSupport/nativeMock';
import { notice, proposalKinds } from '@/testSupport/proposalKinds';
import { renderNative, tap, touchableOf, unmountAll } from '@/testSupport/renderNative';
import type { TestInstance } from 'test-renderer';
import { ProposalCard, type ProposalState } from './conversationProposals';
import type { OpenProposal, ProposalChoice } from './proposalModule';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);

beforeEach(() => resetNativeSystem());
afterEach(async () => {
  await unmountAll();
  onlineManager.setOnline(true);
});

const OPEN_ROOM = 'Otevřít místnost';
const idle: ProposalState = { busy: null, failure: null, outcome: null };
const setOnline = (online: boolean) => act(async () => onlineManager.setOnline(online));

const show = (proposal: OpenProposal, onChoose: (proposal: OpenProposal, choice: ProposalChoice) => void, onOpenRoom: (roomId: string) => void = () => undefined) =>
  renderNative(<ProposalCard proposal={proposal} state={idle} arriving={false} onChoose={onChoose} onOpenRoom={onOpenRoom} />);

const buttons = (card: TestInstance) => touchableOf(card).filter((node) => node.props.accessibilityRole === 'button');
const choices = (card: TestInstance) => buttons(card).filter((node) => node.props.accessibilityLabel !== OPEN_ROOM);

it.each(proposalKinds)('%s bez signálu: ťuknutí nic neodešle a čtečka volbu pozná jako neaktivní', async (_kind, proposal) => {
  const onChoose = vi.fn<(proposal: OpenProposal, choice: ProposalChoice) => void>();
  const card = await show(proposal('room-1'), onChoose);

  await setOnline(false);

  expect(choices(card).length).toBeGreaterThan(0);
  for (const choice of choices(card)) {
    expect(choice.props.accessibilityState.disabled).toBe(true);
    expect(choice.props.accessibilityHint).toBe(offlineMessage);
    await tap(choice);
  }
  expect(onChoose).not.toHaveBeenCalled();
});

it.each(proposalKinds)('%s po připojení: volba je zase aktivní a odešle se', async (_kind, proposal) => {
  const onChoose = vi.fn<(proposal: OpenProposal, choice: ProposalChoice) => void>();
  const card = await show(proposal(null), onChoose);

  await setOnline(false);
  await setOnline(true);

  expect(choices(card).every((choice) => choice.props.accessibilityState.disabled === false && choice.props.accessibilityHint === undefined)).toBe(true);
  await tap(choices(card)[0]);
  expect(onChoose).toHaveBeenCalledTimes(1);
});

it('„Otevřít místnost“ jde i bez signálu: nic neposílá', async () => {
  const onOpenRoom = vi.fn<(roomId: string) => void>();
  const card = await show(notice('room-1'), () => undefined, onOpenRoom);

  await setOnline(false);
  await tap(buttons(card).find((node) => node.props.accessibilityLabel === OPEN_ROOM));

  expect(onOpenRoom).toHaveBeenCalledWith('room-1');
});
