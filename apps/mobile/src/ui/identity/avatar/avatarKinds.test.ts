import { expect, it } from 'vitest';
import { colors, contrastRatio, minimumTextContrast, personColor } from '../../theme';
import { avatarKinds, avatarTone, type AvatarInput, type AvatarKindName } from './avatarKinds';

const personId = '0192f0c1-7a3e-7000-8000-000000000003';

/** Ukázkový vstup pro každý druh; typ chce záznam pro každý druh v registru. */
const samples: { readonly [Kind in AvatarKindName]: AvatarInput<Kind> } = { person: { personId }, self: {} };

it('člověk má barvu z otisku svého ID, vlastní avatar je inkoust s bílými iniciálami a ID nepotřebuje', () => {
  expect(avatarKinds.person.tone({ personId })).toEqual(personColor(personId));
  expect(avatarKinds.self.tone({})).toEqual({ background: colors.fill.ink, foreground: colors.text.onInk });
});

it.each(Object.keys(samples) as AvatarKindName[])('iniciály avataru %s jsou čitelné', (kind) => {
  const tone = avatarTone(kind, samples[kind]);

  expect(contrastRatio(tone.foreground, tone.background)).toBeGreaterThanOrEqual(minimumTextContrast);
});

it('člověk bez ID barvu nedostane (hlídá `tsc`)', () => {
  // @ts-expect-error člověk potřebuje své ID
  const withoutId = () => avatarTone('person', {});

  expect(withoutId).toBeTypeOf('function');
});
