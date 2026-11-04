import { expect, it } from 'vitest';
import { avatarTone } from './avatarKinds';

it('člověk bez ID avatar nedostane, vlastní avatar ID nepotřebuje (hlídá `tsc`)', () => {
  // @ts-expect-error člověk potřebuje své ID
  const withoutId = () => avatarTone('person', {});

  expect(withoutId).toBeTypeOf('function');
  expect(() => avatarTone('self', {})).not.toThrow();
});
