import { describe, expect, it } from 'vitest';
import { fakeServer } from '@/testSupport/fakeServer';
import { apiRegistrationTexts, RegistrationTextsUnavailable } from './apiRegistrationTexts';
import { registrationOf, type ConsentName, type RegistrationTexts } from './RegistrationTexts';

const hash = (digit: string) => digit.repeat(64);
const document = (name: string, digit: string) => ({ name, version: '2026-11-03.1', language: 'cs', hash: hash(digit), content: `# ${name}` });
const legalDocuments = {
  consents: [document('terms', 'a'), document('ai_assistant', 'b')],
  registration_texts: {
    ...document('registration_texts', 'c'),
    sections: {
      title: 'Než spolu začneme',
      explanation: 'Bára je tvoje AI asistentka.\nNevratné kroky ti předloží ke schválení.',
      consents: [
        { name: 'terms', label: 'Souhlasím s obchodními podmínkami.' },
        { name: 'ai_assistant', label: 'Rozumím, že Bára je AI.' },
      ],
      note: 'Jak pracujeme s tvými údaji, najdeš v Informacích o zpracování osobních údajů.',
      submit: 'Vytvořit účet',
    },
  },
  documents: [{ ...document('privacy_notice', 'd'), title: 'Zásady ochrany osobních údajů' }],
};
const texts: RegistrationTexts = {
  title: 'Než spolu začneme',
  explanation: 'Bára je tvoje AI asistentka.\nNevratné kroky ti předloží ke schválení.',
  consents: [
    { name: 'terms', label: 'Souhlasím s obchodními podmínkami.', version: '2026-11-03.1', hash: hash('a') },
    { name: 'ai_assistant', label: 'Rozumím, že Bára je AI.', version: '2026-11-03.1', hash: hash('b') },
  ],
  note: 'Jak pracujeme s tvými údaji, najdeš v Informacích o zpracování osobních údajů.',
  submit: 'Vytvořit účet',
  version: { version: '2026-11-03.1', hash: hash('c') },
  documents: [{ name: 'privacy_notice', title: 'Zásady ochrany osobních údajů', version: '2026-11-03.1', hash: hash('d'), content: '# privacy_notice' }],
};
const load = (reply: Parameters<typeof fakeServer>[0]) => apiRegistrationTexts(fakeServer(reply).api).load();

describe('texty obrazovky registrace z GET /legal-documents', () => {
  it('sekce obrazovky beze změny (i zalomení řádků), políčka s verzí a otiskem svého souhlasu, dokumenty k přečtení s textem odkazu z API', async () => {
    expect(await load(() => ({ status: 200, body: legalDocuments }))).toEqual(texts);
  });

  it('políčko bez znění souhlasu i souhlas bez políčka: texty nejsou použitelné', async () => {
    const withoutConsent = { ...legalDocuments, consents: [document('terms', 'a')] };
    const withoutField = { ...legalDocuments, consents: [...legalDocuments.consents, document('marketing', 'e')] };

    await expect(load(() => ({ status: 200, body: withoutConsent }))).rejects.toBeInstanceOf(RegistrationTextsUnavailable);
    await expect(load(() => ({ status: 200, body: withoutField }))).rejects.toBeInstanceOf(RegistrationTextsUnavailable);
  });

  it('chyba serveru i výpadek sítě: texty se nenačtou', async () => {
    await expect(load(() => ({ status: 503, body: { message: 'Nedostupné' } }))).rejects.toBeInstanceOf(RegistrationTextsUnavailable);
    await expect(load(() => 'network')).rejects.toThrow();
  });
});

describe('registrace se souhlasy', () => {
  it('odejde jen s oběma povinnými souhlasy, na začátku nejsou zaškrtnuté', () => {
    const accepted = (...names: ConsentName[]) => registrationOf(texts, 'male', new Set(names), []);

    expect(accepted()).toBeNull();
    expect(accepted('terms')).toBeNull();
    expect(accepted('ai_assistant')).toBeNull();
    expect(accepted('terms', 'ai_assistant')).toEqual({
      gender: 'male',
      consents: [
        { name: 'terms', version: '2026-11-03.1', hash: hash('a') },
        { name: 'ai_assistant', version: '2026-11-03.1', hash: hash('b') },
      ],
      registration_texts: { version: '2026-11-03.1', hash: hash('c') },
      documents: [{ name: 'privacy_notice', version: '2026-11-03.1', hash: hash('d') }],
      opened_documents: [],
    });
  });

  it('bez vybraného rodu neodejde ani se všemi souhlasy, s rodem ho nese', () => {
    const all = new Set<ConsentName>(['terms', 'ai_assistant']);

    expect(registrationOf(texts, null, all, [])).toBeNull();
    expect(registrationOf(texts, 'female', all, [])?.gender).toBe('female');
  });

  it('bez políček registrace neodejde', () => {
    expect(registrationOf({ ...texts, consents: [] }, 'male', new Set(), [])).toBeNull();
  });

  it('nabídnuté dokumenty odejdou v aktuálním znění, otevřené ve znění, které uživatel viděl', () => {
    const seen = { name: 'privacy_notice', version: '2026-11-03.1', hash: hash('d') } as const;
    const offered = { ...seen, version: '2026-11-10.1', hash: hash('e') };
    const newer = { ...texts, documents: [{ ...offered, title: 'Zásady', content: '# Nové' }] };
    const registration = registrationOf(newer, 'female', new Set<ConsentName>(['terms', 'ai_assistant']), [seen]);

    expect(registration?.documents).toEqual([offered]);
    expect(registration?.opened_documents).toEqual([seen]);
  });

  it('otevřený dokument, který v aktuálních textech už není, neodejde (registraci neblokuje)', () => {
    const seen = { name: 'privacy_notice', version: '2026-11-03.1', hash: hash('d') } as const;
    const registration = registrationOf({ ...texts, documents: [] }, 'female', new Set<ConsentName>(['terms', 'ai_assistant']), [seen]);

    expect(registration?.documents).toEqual([]);
    expect(registration?.opened_documents).toEqual([]);
  });
});
