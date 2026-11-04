import { expect, it } from 'vitest';
import { colors, contrastRatio, minimumTextContrast, personColor } from '../../theme';
import { avatarKinds } from './avatarKinds';

const id = '0192f0c1-7a3e-7000-8000-000000000003';

it('člověk má barvu z otisku svého ID, vlastní avatar je inkoust s bílými iniciálami', () => {
  expect(avatarKinds.person.tone(id)).toEqual(personColor(id));
  expect(avatarKinds.self.tone(id)).toEqual({ background: colors.fill.ink, foreground: colors.text.onInk });
});

it.each(Object.entries(avatarKinds))('iniciály avataru %s jsou čitelné', (_kind, kind) => {
  const tone = kind.tone(id);

  expect(contrastRatio(tone.foreground, tone.background)).toBeGreaterThanOrEqual(minimumTextContrast);
});
