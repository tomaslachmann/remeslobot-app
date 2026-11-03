import { describe, expect, it } from 'vitest';
import type { RegistrationTexts, RegistrationTextsSource } from './RegistrationTexts';
import { RegistrationTextsLoader } from './RegistrationTextsLoader';

const texts = (version: string): RegistrationTexts => ({
  title: 'Než spolu začneme',
  explanation: 'Vysvětlení',
  consents: [{ name: 'terms', label: 'Podmínky', version, hash: 'a'.repeat(64) }],
  note: 'Informace',
  submit: 'Vytvořit účet',
  version: { version, hash: 'c'.repeat(64) },
  documents: [],
});

/** Zdroj, jehož odpovědi test pouští ručně jednu po druhé. */
function manualSource() {
  const pending: { resolve: (texts: RegistrationTexts) => void; reject: (error: Error) => void }[] = [];
  const source: RegistrationTextsSource = { load: () => new Promise((resolve, reject) => pending.push({ resolve, reject })) };

  return { source, next: () => pending.shift()! };
}

describe('načítání textů registrace', () => {
  it('po chybě „Zkusit znovu“ texty načte', async () => {
    const { source, next } = manualSource();
    const loader = new RegistrationTextsLoader(source);

    const first = loader.load();
    next().reject(new Error('Network request failed'));
    await first;
    expect(loader.state()).toEqual({ status: 'failed' });

    const retry = loader.load();
    expect(loader.state()).toEqual({ status: 'loading', texts: null });
    next().resolve(texts('2026-11-03.1'));
    await retry;
    expect(loader.state()).toEqual({ status: 'ready', texts: texts('2026-11-03.1') });
  });

  it('nové znění: během načítání zůstanou staré texty ve stavu načítání, pak přijdou nové', async () => {
    const { source, next } = manualSource();
    const loader = new RegistrationTextsLoader(source);
    const first = loader.load();
    next().resolve(texts('2026-11-03.1'));
    await first;

    const reload = loader.load();
    expect(loader.state()).toEqual({ status: 'loading', texts: texts('2026-11-03.1') });
    next().resolve(texts('2026-11-10.1'));
    await reload;
    expect(loader.state()).toEqual({ status: 'ready', texts: texts('2026-11-10.1') });
  });

  it('nové znění se nenačte: obrazovka nabídne opakování, staré texty už neukáže', async () => {
    const { source, next } = manualSource();
    const loader = new RegistrationTextsLoader(source);
    const first = loader.load();
    next().resolve(texts('2026-11-03.1'));
    await first;

    const reload = loader.load();
    next().reject(new Error('Network request failed'));
    await reload;
    expect(loader.state()).toEqual({ status: 'failed' });
  });

  it('starší pokus, který doběhne později, výsledek nepřepíše', async () => {
    const { source, next } = manualSource();
    const loader = new RegistrationTextsLoader(source);
    const older = loader.load();
    const newer = loader.load();
    const [olderReply, newerReply] = [next(), next()];

    newerReply.resolve(texts('2026-11-10.1'));
    await newer;
    olderReply.reject(new Error('Network request failed'));
    await older;
    expect(loader.state()).toEqual({ status: 'ready', texts: texts('2026-11-10.1') });
  });
});
