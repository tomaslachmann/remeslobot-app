import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { act, type ReactElement } from 'react';
import { resetNativeSystem } from '@/testSupport/nativeMock';
import { buttonNamed, byLabel, labelledOf, renderNative, tap, textsOf, unmountAll } from '@/testSupport/renderNative';
import type { ConversationBlock } from '@/conversation/blocks/blockModule';
import { blockTexts } from '@/conversation/blocks/blockTexts';
import { BlockView } from '@/conversation/blocks/conversationBlocks';
import { blockSamples, sampleToday } from '@/conversation/blocks/stories/blockSamples';
import { SamplePlayerContext, type SamplePlayer } from './samplePlayer';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('@/ui/icon/Icon', async () => (await import('@/testSupport/nativeMock')).iconMock);

beforeEach(resetNativeSystem);
afterEach(unmountAll);

const withSamples: ConversationBlock = {
  type: 'assistant_pairs',
  slots: { pairs: blockSamples.assistantPairs.slots.pairs.map((pair) => ({ ...pair, sample_url: pair.key === 'petr' ? null : `https://api.test/samples/${pair.key}.mp3` })) },
};

const fakePlayer = () => {
  const finish: { current: () => void } = { current: () => undefined };
  const player: SamplePlayer = { play: vi.fn((_url: string, onFinished: () => void) => void (finish.current = onFinished)), stop: vi.fn() };

  return { player, finish };
};

const delivered = () => vi.fn((_text: string) => Promise.resolve(true));

const show = (block: ConversationBlock, sendText: (text: string) => Promise<boolean> = delivered(), player: SamplePlayer | null = null, busy = false) => {
  const view: ReactElement = (
    <SamplePlayerContext.Provider value={player}>
      <BlockView block={block} today={sampleToday} openSection={vi.fn()} openPerson={vi.fn()} sendText={sendText} busy={busy} />
    </SamplePlayerContext.Provider>
  );

  return renderNative(view);
};

const row = (view: Awaited<ReturnType<typeof show>>, name: string) => labelledOf(view).find((node) => String(node.props.accessibilityLabel).startsWith(`${name}, `));

it('ťuknutí na dvojici pošle Báře volbu a blok se zavře: druhé ťuknutí nic neposlá', async () => {
  const sendText = delivered();
  const view = await show(blockSamples.assistantPairs, sendText);

  await tap(row(view, 'Tomáš'));
  await tap(row(view, 'Eva'));

  expect(sendText).toHaveBeenCalledTimes(1);
  expect(sendText).toHaveBeenCalledWith('Vybírám dvojici Tomáš, mužský hlas.');
  expect(row(view, 'Eva')?.props.accessibilityState).toEqual({ disabled: true });
});

it('zvolená dvojice je označená „Zvoleno“ a vybraná pro čtečku, ostatní už nemají šipku ani roli tlačítka', async () => {
  const view = await show(blockSamples.assistantPairs);

  await tap(row(view, 'Tomáš'));

  expect(textsOf(view)).toContain('Zvoleno');
  expect(textsOf(view).filter((text) => text === 'Zvoleno')).toHaveLength(1);
  expect(labelledOf(view).find((node) => String(node.props.accessibilityLabel).startsWith('Tomáš, '))?.props.accessibilityState).toEqual({ disabled: true, selected: true });
  expect(labelledOf(view).find((node) => String(node.props.accessibilityLabel).startsWith('Eva, '))?.props.accessibilityRole).toBeUndefined();
});

it('zpráva neodešla: blok zůstane otevřený a jde ťuknout znovu', async () => {
  const sendText = vi.fn().mockResolvedValueOnce(false).mockResolvedValue(true);
  const view = await show(blockSamples.assistantPairs, sendText);

  await tap(row(view, 'Eva'));
  expect(textsOf(view)).not.toContain('Zvoleno');
  await tap(row(view, 'Eva'));

  expect(sendText).toHaveBeenCalledTimes(2);
  expect(textsOf(view)).toContain('Zvoleno');
});

it('věta nesmí odejít (odesílá se jiná zpráva nebo je připojená karta): řádky jsou neaktivní a nic se neposílá', async () => {
  const sendText = delivered();
  const view = await show(blockSamples.assistantPairs, sendText, null, true);

  await tap(row(view, 'Eva'));

  expect(sendText).not.toHaveBeenCalled();
  expect(row(view, 'Eva')?.props.accessibilityState).toEqual({ disabled: true });
});

it('jméno a hlas určují každou ze čtyř dvojic jednoznačně (věta Báře se nezmate)', () => {
  const sentences = blockSamples.assistantPairs.slots.pairs.map((pair) => blockTexts.assistantPairs.choose(pair.name, pair.voice));

  expect(new Set(sentences).size).toBe(4);
  expect(new Set(blockSamples.assistantPairs.slots.pairs.map((pair) => pair.name)).size).toBe(4);
});

it('řádek říká čtečce jméno, hlas a popis a jako tlačítko, co udělá', async () => {
  const view = await show(blockSamples.assistantPairs);

  expect(row(view, 'Bára')?.props).toMatchObject({ accessibilityLabel: 'Bára, ženský hlas · klidná, vlídná', accessibilityRole: 'button', accessibilityHint: 'Vybere tuhle dvojici jméno a hlas' });
});

it('ukázka chybí: tlačítko ukázky není a výběr jde', async () => {
  const sendText = delivered();
  const view = await show(blockSamples.assistantPairs, sendText, fakePlayer().player);

  expect(byLabel(view, 'Přehrát ukázku hlasu: Bára')).toBeUndefined();
  await tap(row(view, 'Eva'));
  expect(sendText).toHaveBeenCalledWith('Vybírám dvojici Eva, ženský hlas.');
});

it('ukázka je, ale přehrávač není: tlačítko ukázky není a výběr jde', async () => {
  const sendText = delivered();
  const view = await show(withSamples, sendText, null);

  expect(byLabel(view, 'Přehrát ukázku hlasu: Bára')).toBeUndefined();
  await tap(row(view, 'Bára'));
  expect(sendText).toHaveBeenCalledTimes(1);
});

it('ťuknutí na ukázku ji přehraje, druhé ťuknutí ji zastaví; dvojice bez ukázky tlačítko nemá', async () => {
  const { player } = fakePlayer();
  const view = await show(withSamples, delivered(), player);

  await tap(buttonNamed(view, 'Přehrát ukázku hlasu: Eva'));
  expect(player.play).toHaveBeenCalledWith('https://api.test/samples/eva.mp3', expect.any(Function));
  await tap(buttonNamed(view, 'Zastavit ukázku hlasu: Eva'));
  expect(buttonNamed(view, 'Přehrát ukázku hlasu: Eva')).toBeDefined();
  expect(player.play).toHaveBeenCalledTimes(1);
  expect(byLabel(view, 'Přehrát ukázku hlasu: Petr')).toBeUndefined();
});

it('ukázka jiné dvojice přebije běžící a doběhnutá se vrátí na „Ukázka“', async () => {
  const { player, finish } = fakePlayer();
  const view = await show(withSamples, delivered(), player);

  await tap(buttonNamed(view, 'Přehrát ukázku hlasu: Eva'));
  await tap(buttonNamed(view, 'Přehrát ukázku hlasu: Tomáš'));
  expect(buttonNamed(view, 'Přehrát ukázku hlasu: Eva')).toBeDefined();
  expect(buttonNamed(view, 'Zastavit ukázku hlasu: Tomáš')).toBeDefined();

  await act(async () => finish.current());
  expect(buttonNamed(view, 'Přehrát ukázku hlasu: Tomáš')).toBeDefined();
});

it('výběr zastaví ukázku a schová tlačítka ukázek', async () => {
  const sendText = delivered();
  const { player } = fakePlayer();
  const view = await show(withSamples, sendText, player);

  await tap(buttonNamed(view, 'Přehrát ukázku hlasu: Eva'));
  await tap(row(view, 'Eva'));

  expect(player.stop).toHaveBeenCalled();
  expect(sendText).toHaveBeenCalledWith('Vybírám dvojici Eva, ženský hlas.');
  expect(byLabel(view, 'Přehrát ukázku hlasu: Bára')).toBeUndefined();
});

it('přehrávač, který selže, nepřipraví o výběr', async () => {
  const sendText = delivered();
  const player: SamplePlayer = { play: () => { throw new Error('bez sítě'); }, stop: vi.fn() };
  const view = await show(withSamples, sendText, player);

  await tap(buttonNamed(view, 'Přehrát ukázku hlasu: Eva'));
  expect(buttonNamed(view, 'Přehrát ukázku hlasu: Eva')).toBeDefined();
  await tap(row(view, 'Eva'));
  expect(sendText).toHaveBeenCalledTimes(1);
});
