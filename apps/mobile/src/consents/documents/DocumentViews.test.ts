import { describe, expect, it } from 'vitest';
import type { ReadableDocument } from '@/consents/RegistrationTexts';
import { DocumentViews } from './DocumentViews';

const notice = (version: string, digit: string) => ({ name: 'privacy_notice', version, hash: digit.repeat(64) }) as const;

describe('otevřené dokumenty k přečtení', () => {
  it('na začátku žádný, otevřený se zapamatuje jen se jménem, verzí a otiskem', () => {
    const views = new DocumentViews();
    expect(views.all()).toEqual([]);

    const opened: ReadableDocument = { ...notice('2026-11-03.1', 'd'), title: 'Zásady ochrany osobních údajů', content: '# Informace' };
    views.record(opened);

    expect(views.all()).toEqual([notice('2026-11-03.1', 'd')]);
  });

  it('znovu otevřený dokument platí ve znění, které uživatel viděl naposledy', () => {
    const views = new DocumentViews();

    views.record(notice('2026-11-03.1', 'd'));
    views.record(notice('2026-11-10.1', 'e'));

    expect(views.all()).toEqual([notice('2026-11-10.1', 'e')]);
  });
});
