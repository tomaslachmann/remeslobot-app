import { afterEach, expect, it, vi } from 'vitest';
import type { TestInstance } from 'test-renderer';
import { pressByLabel, renderNative, textsOf, unmountAll, visibleToReaderOf } from '../../../testSupport/renderNative';
import { StepLogRow } from './StepLogRow';

vi.mock('react-native', async () => (await import('../../../testSupport/nativeMock')).reactNativeMock);
vi.mock('../../icon/Icon', async () => (await import('../../../testSupport/nativeMock')).iconMock);

afterEach(unmountAll);

/** Prvky, které čtečka přečte s popiskem: odkaz na krok i tlačítko „Vrátit“ (to není `accessible` výslovně). */
const labelledOf = (row: TestInstance) => visibleToReaderOf(row).filter((node) => node.props.accessibilityLabel);

it('ťuknutí na krok vede zpět do rozhovoru', async () => {
  const onOpen = vi.fn();
  const row = await renderNative(<StepLogRow time="15:12" icon="checks" step="Horáková přečetla nabídku" onOpen={onOpen} />);

  await pressByLabel(row, '15:12, Horáková přečetla nabídku');

  expect(onOpen).toHaveBeenCalledOnce();
});

it('krok, který ještě nedošel k zákazníkovi, jde vrátit; vrácení neotevře rozhovor', async () => {
  const onOpen = vi.fn();
  const onUndo = vi.fn();
  const row = await renderNative(<StepLogRow time="14:40" icon="email" step="Odeslán e-mail Svobodovi" onOpen={onOpen} onUndo={onUndo} />);

  await pressByLabel(row, 'Vrátit');

  expect(onUndo).toHaveBeenCalledOnce();
  expect(onOpen).not.toHaveBeenCalled();
});

it('krok bez možnosti vrácení „Vrátit“ neukáže', async () => {
  const row = await renderNative(<StepLogRow time="14:38" icon="receipt" step="Vystavena faktura 2026-042" onOpen={vi.fn()} />);

  expect(textsOf(row)).toEqual(['14:38', 'Vystavena faktura 2026-042']);
  expect(labelledOf(row).map((node) => node.props.accessibilityLabel)).toEqual(['14:38, Vystavena faktura 2026-042']);
});

it('čtečka přečte krok jako odkaz a „Vrátit“ jako samostatné tlačítko', async () => {
  const row = await renderNative(<StepLogRow time="14:40" icon="email" step="Odeslán e-mail Svobodovi" onOpen={vi.fn()} onUndo={vi.fn()} />);

  expect(labelledOf(row).map((node) => [node.props.accessibilityRole, node.props.accessibilityLabel])).toEqual([
    ['link', '14:40, Odeslán e-mail Svobodovi'],
    ['button', 'Vrátit'],
  ]);
});
