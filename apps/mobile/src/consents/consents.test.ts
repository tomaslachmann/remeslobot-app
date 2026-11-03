import { describe, expect, it } from 'vitest';
import { placeholderRegistrationTexts, RegistrationTextsUnavailable } from './placeholderRegistrationTexts';
import { registrationOf, type ConsentName, type RegistrationTexts } from './RegistrationTexts';

const hash = (digit: string) => digit.repeat(64);
const texts: RegistrationTexts = {
  title: 'Nadpis',
  consents: [
    { name: 'terms', label: 'Podmínky', version: '2026-11-03.1', hash: hash('a') },
    { name: 'ai_assistant', label: 'Pravidla AI', version: '2026-11-03.1', hash: hash('b') },
  ],
  privacyNotice: 'Informace o údajích',
  submit: 'Tlačítko',
  version: { version: '2026-11-03.1', hash: hash('c') },
};

describe('registrace se souhlasy', () => {
  it('odejde jen s oběma povinnými souhlasy, na začátku nejsou zaškrtnuté', () => {
    const accepted = (...names: ConsentName[]) => registrationOf(texts, new Set(names));

    expect(accepted()).toBeNull();
    expect(accepted('terms')).toBeNull();
    expect(accepted('ai_assistant')).toBeNull();
    expect(accepted('terms', 'ai_assistant')).toEqual({
      consents: [
        { name: 'terms', version: '2026-11-03.1', hash: hash('a') },
        { name: 'ai_assistant', version: '2026-11-03.1', hash: hash('b') },
      ],
      registration_texts: { version: '2026-11-03.1', hash: hash('c') },
    });
  });

  it('bez políček registrace neodejde', () => {
    expect(registrationOf({ ...texts, consents: [] }, new Set())).toBeNull();
  });

  it('do #179 texty nejsou kde vzít a nic se neodhaduje', async () => {
    await expect(placeholderRegistrationTexts.load()).rejects.toBeInstanceOf(RegistrationTextsUnavailable);
  });
});
