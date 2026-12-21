import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import type { ConversationBlock } from '@/conversation/blocks/blockModule';
import { BlockView } from '@/conversation/blocks/conversationBlocks';
import { blockSamples, sampleToday } from '@/conversation/blocks/stories/blockSamples';
import { resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, labelledOf, renderNative, tap, textsOf, unmountAll } from '@/testSupport/renderNative';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);
vi.mock('react-native-safe-area-context', async () => (await import('@/testSupport/nativeMock')).safeAreaMock);
vi.mock('expo-router', async () => (await import('@/testSupport/nativeMock')).routerMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);

beforeEach(resetNativeSystem);
afterEach(unmountAll);

/** Čtvrtek 29. 10. má v ukázkovém týdnu dva termíny (Svoboda, Horáková). */
const thursday = /^čtvrtek 29\. října/;
const SUMMARY = 'Shrň mi den, čtvrtek 29. října';
const [, svoboda, horakova] = blockSamples.week.slots.appointments;

const monthWithTwo: ConversationBlock = {
  type: 'schedule_month',
  slots: { ...blockSamples.month.slots, appointments: [...blockSamples.month.slots.appointments, { ...blockSamples.month.slots.appointments[0]!, appointment_id: 'druhy', start: '2026-11-02T17:00:00+01:00', end: '2026-11-02T18:00:00+01:00' }] },
};

async function render(block: ConversationBlock, { busy = false }: { busy?: boolean } = {}) {
  const openDetail = vi.fn();
  const sendText = vi.fn(() => Promise.resolve(true));
  const screen = await renderNative(<BlockView block={block} today={sampleToday} openSection={vi.fn()} openPerson={vi.fn()} sendText={sendText} busy={busy} openDetail={openDetail} />);

  return { screen, openDetail, sendText };
}

const state = (screen: Awaited<ReturnType<typeof render>>['screen'], label: RegExp) => buttonNamed(screen, label)?.props.accessibilityState;
const labels = (screen: Awaited<ReturnType<typeof render>>['screen']) => labelledOf(screen).map((node) => String(node.props.accessibilityLabel));

it('týden: den s víc termíny je sbalený, ťuknutí ho rozbalí a druhé sbalí; stav a nápověda pro čtečku se mění', async () => {
  const { screen, sendText, openDetail } = await render(blockSamples.week);

  expect(state(screen, thursday)).toEqual({ expanded: false });
  expect(buttonNamed(screen, thursday)?.props.accessibilityHint).toBe('Ukáže termíny toho dne');
  expect(buttonNamed(screen, SUMMARY)).toBeUndefined();

  await tap(buttonNamed(screen, thursday));
  expect(state(screen, thursday)).toEqual({ expanded: true });
  expect(buttonNamed(screen, thursday)?.props.accessibilityHint).toBe('Schová termíny toho dne');
  expect(labels(screen)).toEqual(expect.arrayContaining([expect.stringMatching(/^od 8:00 do 12:00, Svoboda/), expect.stringMatching(/^od 13:00 do 14:00, Horáková/), SUMMARY]));
  // Rozbalení nepošle nic Báře a nic neotevře.
  expect(sendText).not.toHaveBeenCalled();
  expect(openDetail).not.toHaveBeenCalled();

  await tap(buttonNamed(screen, thursday));
  expect(state(screen, thursday)).toEqual({ expanded: false });
  expect(buttonNamed(screen, SUMMARY)).toBeUndefined();
});

it('týden: ťuknutí na termín rozbaleného dne otevře detail právě toho termínu', async () => {
  const { screen, openDetail } = await render(blockSamples.week);
  await tap(buttonNamed(screen, thursday));
  await tap(buttonNamed(screen, /^od 13:00 do 14:00, Horáková/));

  expect(openDetail).toHaveBeenCalledExactlyOnceWith({ kind: 'appointment', id: horakova?.appointment_id });
  expect(svoboda?.appointment_id).not.toBe(horakova?.appointment_id);
  // Bez ťuknutí na jiný den zůstává rozbalený (po zavření detailu je řemeslník zpět u něj).
  expect(state(screen, thursday)).toEqual({ expanded: true });
});

it('„Shrň mi den“ pošle Báře větu s dnem slovy; je-li zaneprázdněná, tlačítko je neaktivní a nic se neodešle', async () => {
  const { screen, sendText } = await render(blockSamples.week);
  await tap(buttonNamed(screen, thursday));
  await tap(buttonNamed(screen, SUMMARY));
  expect(sendText).toHaveBeenCalledExactlyOnceWith('Shrň mi den: čtvrtek 29. října');

  await unmountAll();
  const busy = await render(blockSamples.week, { busy: true });
  await tap(buttonNamed(busy.screen, thursday));
  expect(buttonNamed(busy.screen, SUMMARY)?.props.accessibilityState).toEqual(expect.objectContaining({ disabled: true }));
  await tap(buttonNamed(busy.screen, SUMMARY));
  expect(busy.sendText).not.toHaveBeenCalled();
  expect(buttonNamed(busy.screen, SUMMARY)?.props.accessibilityHint).toBe('Pošle Báře prosbu o shrnutí toho dne');
});

it('týden: den s jedním termínem nerozbaluje, otevře rovnou detail', async () => {
  const { screen, openDetail } = await render(blockSamples.week);

  expect(buttonNamed(screen, /^úterý 27\. října/)?.props.accessibilityState).toBeUndefined();
  await tap(buttonNamed(screen, /^úterý 27\. října/));
  expect(openDetail).toHaveBeenCalledExactlyOnceWith({ kind: 'appointment', id: blockSamples.week.slots.appointments[0]?.appointment_id });
});

it('měsíc: den s víc termíny se vybere a jeho termíny stojí pod mřížkou s nadpisem dne; jiný den seznam vymění, vybraný ho sbalí', async () => {
  const { screen } = await render(monthWithTwo);
  const monday = /^pondělí 2\. listopadu/;

  expect(state(screen, monday)).toEqual({ expanded: false });
  await tap(buttonNamed(screen, monday));
  expect(state(screen, monday)).toEqual({ expanded: true });
  expect(buttonNamed(screen, 'Shrň mi den, pondělí 2. listopadu')).toBeDefined();
  expect(textsOf(screen)).toContain('Pondělí 2. listopadu');

  await tap(buttonNamed(screen, monday));
  expect(state(screen, monday)).toEqual({ expanded: false });
  expect(buttonNamed(screen, 'Shrň mi den, pondělí 2. listopadu')).toBeUndefined();
});
