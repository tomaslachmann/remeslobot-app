import { act } from 'react';
import type { TestInstance } from 'test-renderer';
import { afterEach, expect, it, vi } from 'vitest';
import { byLabel, byType, renderNative, rerenderNative, textsOf, unmountAll } from '@/testSupport/renderNative';
import { SignaturePad } from './SignaturePad';
import { emptySignature, hasInk, strokePath, type Signature } from './strokes';

vi.mock('react-native', async () => (await import('@/testSupport/nativeMock')).reactNativeMock);
vi.mock('react-native-svg', async () => (await import('@/testSupport/nativeMock')).svgMock);

afterEach(() => unmountAll());

const LABEL = 'Podpis zákazníka';
const texts = { placeholder: 'Tady se podepište', accessibilityLabel: LABEL, valueText: { empty: 'Bez podpisu', signed: 'Podepsáno' } };
const touch = (x: number, y: number) => ({ nativeEvent: { locationX: x, locationY: y } });

/** Plocha 300 × 180 bodů; `changes` jsou podpisy, které předala volajícímu. */
async function pad(signature: Signature = emptySignature, disabled = false) {
  const changes: Signature[] = [];
  const element = (value: Signature) => <SignaturePad signature={value} onChange={(next) => changes.push(next)} disabled={disabled} {...texts} />;
  const screen = await renderNative(element(signature));
  await act(async () => byLabel(screen, LABEL)?.props.onLayout({ nativeEvent: { layout: { x: 0, y: 0, width: 300, height: 180 } } }));

  return { screen, changes, show: (value: Signature) => rerenderNative(element(value)), disable: () => ((disabled = true), rerenderNative(element(signature))) };
}

const fire = (screen: TestInstance, handler: string, x = 0, y = 0) => act(async () => byLabel(screen, LABEL)?.props[handler](touch(x, y)));
const paths = (screen: TestInstance) => byType(screen, 'Path').map((path) => path.props.d);

it('prázdná plocha říká, kam se podepsat, a čtečka ji přečte jako jeden prvek bez podpisu', async () => {
  const { screen } = await pad();
  const view = byLabel(screen, LABEL);

  expect(textsOf(screen)).toEqual([texts.placeholder]);
  expect(view?.props.accessible).toBe(true);
  expect(view?.props.accessibilityValue).toEqual({ text: 'Bez podpisu' });
});

it('tah je vidět už během kreslení a volajícímu se předá po zvednutí prstu s rozměrem plochy', async () => {
  const { screen, changes } = await pad();

  await fire(screen, 'onResponderGrant', 10, 20);
  await fire(screen, 'onResponderMove', 60, 40);
  expect(paths(screen)).toEqual(['M10 20L60 40']);
  expect(changes).toEqual([]);

  await fire(screen, 'onResponderMove', 120, 90);
  await fire(screen, 'onResponderRelease', 120, 90);

  expect(changes).toEqual([{ width: 300, height: 180, strokes: [[{ x: 10, y: 20 }, { x: 60, y: 40 }, { x: 120, y: 90 }]] }]);
});

it('další tah se přidá k těm, které už na ploše jsou', async () => {
  const first = { width: 300, height: 180, strokes: [[{ x: 1, y: 1 }, { x: 50, y: 50 }]] };
  const { screen, changes } = await pad(first);

  await fire(screen, 'onResponderGrant', 100, 100);
  await fire(screen, 'onResponderMove', 150, 120);
  await fire(screen, 'onResponderRelease', 150, 120);

  expect(changes.at(-1)?.strokes).toHaveLength(2);
  expect(byLabel(screen, LABEL)?.props.accessibilityValue).toEqual({ text: 'Podepsáno' });
});

it('prst, který z plochy vyjede, kreslí po jejím okraji', async () => {
  const { screen, changes } = await pad();

  await fire(screen, 'onResponderGrant', 290, 170);
  await fire(screen, 'onResponderMove', 400, -30);
  await fire(screen, 'onResponderRelease', 400, -30);

  expect(changes.at(-1)?.strokes).toEqual([[{ x: 290, y: 170 }, { x: 300, y: 0 }]]);
});

it('plocha si dotyk nenechá vzít a tah přerušený systémem se neztratí', async () => {
  const { screen, changes } = await pad();
  const view = byLabel(screen, LABEL);

  expect(view?.props.onStartShouldSetResponder()).toBe(true);
  expect(view?.props.onMoveShouldSetResponder()).toBe(true);
  expect(view?.props.onResponderTerminationRequest()).toBe(false);

  await fire(screen, 'onResponderGrant', 10, 10);
  await fire(screen, 'onResponderMove', 50, 50);
  await fire(screen, 'onResponderTerminate');

  expect(changes.at(-1)?.strokes).toEqual([[{ x: 10, y: 10 }, { x: 50, y: 50 }]]);
});

it('vypnutá plocha dotyk nebere a čtečka ji slyší jako nedostupnou', async () => {
  const { screen } = await pad(emptySignature, true);
  const view = byLabel(screen, LABEL);

  expect(view?.props.onStartShouldSetResponder()).toBe(false);
  expect(view?.props.onMoveShouldSetResponder()).toBe(false);
  expect(view?.props.accessibilityState).toEqual({ disabled: true });
});

it('tah začatý před vypnutím plochy se po zvednutí prstu zahodí', async () => {
  const { screen, changes, disable } = await pad();
  await fire(screen, 'onResponderGrant', 10, 10);
  await fire(screen, 'onResponderMove', 80, 80);

  await disable();
  await fire(screen, 'onResponderRelease', 80, 80);

  expect(changes).toEqual([]);
  expect(paths(screen)).toEqual([]);
});

it('smazaný podpis z plochy zmizí', async () => {
  const { screen, show } = await pad({ width: 300, height: 180, strokes: [[{ x: 1, y: 1 }, { x: 5, y: 5 }]] });
  expect(paths(screen)).toEqual(['M1 1L5 5']);

  await show(emptySignature);

  expect(paths(screen)).toEqual([]);
  expect(textsOf(screen)).toEqual([texts.placeholder]);
});

it('ťuknutí ani chvění prstu na místě podpis není; čára podpis je, když je známý rozměr plochy', () => {
  const dot = { width: 300, height: 180, strokes: [[{ x: 5, y: 5 }]] };

  expect(hasInk(emptySignature)).toBe(false);
  expect(hasInk(dot)).toBe(false);
  expect(hasInk({ ...dot, strokes: [[{ x: 100, y: 100 }, { x: 101, y: 100 }]] })).toBe(false);
  const line = { ...dot, strokes: [...dot.strokes, [{ x: 1, y: 1 }, { x: 16, y: 1 }], [{ x: 1, y: 9 }, { x: 6, y: 9 }]] };
  expect(hasInk(line)).toBe(true);
  expect(hasInk({ ...line, width: 0 })).toBe(false);
  expect(strokePath(dot.strokes[0] ?? [])).toBe('M5 5l0 0');
});
