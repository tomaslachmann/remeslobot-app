import type { TestInstance } from 'test-renderer';
import { textsOf } from './renderNative';

const spoken = (screen: TestInstance, prop: 'accessibilityLabel' | 'accessibilityHint') => screen.queryAll((node) => typeof node.props[prop] === 'string').map((node) => String(node.props[prop]));

/** Všechno, co obrazovka napíše a co přečte čtečka: texty, popisky i nápovědy (testy jména parťáka, #457). */
export const shownAndHeard = (screen: TestInstance): string[] => [...textsOf(screen), ...spoken(screen, 'accessibilityLabel'), ...spoken(screen, 'accessibilityHint')];

/** Co z toho jmenuje výchozího parťáka v kterémkoli tvaru („Bára“, „Báře“, „Bářiny“). */
export const namingBara = (all: readonly string[]): string[] => all.filter((text) => text.includes('Bár') || text.includes('Bář'));
