import { expect, it } from 'vitest';
import { orbMotion } from './orbMotion';
import { orbStateNames, orbStates, type OrbState } from './orbStates';

it.each(orbStateNames)('s „Omezit pohyb“ se koule ve stavu %s nehýbe: neotáčí, nedýchá ani neanimuje velikost', (state) => {
  expect(orbMotion(state, true)).toEqual({ spin: false, breathe: false, animateScale: false });
});

it('bez „Omezit pohyb“ se koule otáčí a dýchá, jen když Bára mluví, přemýšlí nebo poslouchá nahrávání', () => {
  const moving = ['speaking', 'hearing', 'holding', 'thinking'];
  for (const state of moving) {
    expect(orbMotion(state as OrbState, false)).toEqual({ spin: true, breathe: true, animateScale: true });
  }
  for (const state of orbStateNames.filter((name) => !moving.includes(name))) {
    expect(orbMotion(state, false)).toEqual({ spin: false, breathe: false, animateScale: true });
  }
});

it('každý stav koule má slovo (stav nikdy jen barvou ani pohybem)', () => {
  for (const look of Object.values(orbStates)) {
    expect(look.word.trim()).not.toBe('');
  }
});
