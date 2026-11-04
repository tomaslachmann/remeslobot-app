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
  const row = await renderNative(<StepLogRow state="taken" time="15:07" icon="email" step="Odeslala nabídku Horákové" origin="schválil jsi ty" onOpen={onOpen} />);

  await pressByLabel(row, '15:07, Odeslala nabídku Horákové, schválil jsi ty');

  expect(onOpen).toHaveBeenCalledOnce();
});

it('krok, který ještě nedošel k zákazníkovi, jde vrátit; vrácení neotevře rozhovor', async () => {
  const onOpen = vi.fn();
  const onUndo = vi.fn();
  const row = await renderNative(
    <StepLogRow state="taken" time="14:40" icon="email" step="Odeslán e-mail Svobodovi" origin="schválil jsi ty" onOpen={onOpen} onUndo={onUndo} />,
  );

  await pressByLabel(row, 'Vrátit');

  expect(onUndo).toHaveBeenCalledOnce();
  expect(onOpen).not.toHaveBeenCalled();
});

it('krok bez možnosti vrácení ukáže čas, krok a odkud je, bez „Vrátit“', async () => {
  const row = await renderNative(<StepLogRow state="taken" time="9:41" icon="phoneIncoming" step="Vzala hovor od Horákové" origin="představila se jako AI · 1:12" onOpen={vi.fn()} />);

  expect(textsOf(row)).toEqual(['9:41', 'Vzala hovor od Horákové', 'představila se jako AI · 1:12']);
  expect(labelledOf(row).map((node) => node.props.accessibilityLabel)).toEqual(['9:41, Vzala hovor od Horákové, představila se jako AI · 1:12']);
});

it('čtečka přečte krok jako odkaz a „Vrátit“ jako samostatné tlačítko', async () => {
  const row = await renderNative(
    <StepLogRow state="taken" time="14:40" icon="email" step="Odeslán e-mail Svobodovi" origin="schválil jsi ty" onOpen={vi.fn()} onUndo={vi.fn()} />,
  );

  expect(labelledOf(row).map((node) => [node.props.accessibilityRole, node.props.accessibilityLabel])).toEqual([
    ['link', '14:40, Odeslán e-mail Svobodovi, schválil jsi ty'],
    ['button', 'Vrátit'],
  ]);
});

it('zahozený krok řekne slovem „zahodila“ i s důvodem a čtečka to přečte s krokem', async () => {
  const onOpen = vi.fn();
  const row = await renderNative(<StepLogRow state="discarded" time="7:20" step="Návrh slevy pro Dvořáka" reason="nesedí s pravidly" onOpen={onOpen} />);

  expect(textsOf(row)).toEqual(['7:20', 'Návrh slevy pro Dvořáka', 'zahodila, nesedí s pravidly']);

  await pressByLabel(row, '7:20, Návrh slevy pro Dvořáka, zahodila, nesedí s pravidly');

  expect(onOpen).toHaveBeenCalledOnce();
});
