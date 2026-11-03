import { expect, it } from 'vitest';
import { placeholderRegistrationTexts } from './placeholderRegistrationTexts';
import { allAccepted, type ConsentName } from './RegistrationTexts';

it('registrace odejde jen s oběma povinnými souhlasy, na začátku nejsou zaškrtnuté', async () => {
  const { consents } = await placeholderRegistrationTexts.load();
  const accepted = (...names: ConsentName[]) => allAccepted(consents, new Set(names));

  expect(consents.map((field) => field.name)).toEqual(['terms', 'ai_assistant']);
  expect(accepted()).toBe(false);
  expect(accepted('terms')).toBe(false);
  expect(accepted('ai_assistant')).toBe(false);
  expect(accepted('terms', 'ai_assistant')).toBe(true);
});

it('bez políček registrace neodejde', () => {
  expect(allAccepted([], new Set())).toBe(false);
});
