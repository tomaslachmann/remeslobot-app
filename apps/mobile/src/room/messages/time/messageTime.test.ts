import { afterEach, describe, expect, it, vi } from 'vitest';
import { messageTime } from './messageTime';

const at = (iso: string) => new Date(iso);

describe('v pásmu firmy, ať je telefon kdekoli', () => {
  /** Středa 4. 11. 2026 v 16:00 v Praze (15:00 UTC); v Aucklandu je už čtvrtek 5. 11. 4:00. */
  const now = at('2026-11-04T15:00:00Z');

  it.each([
    ['dnešní jako „dnes“ s časem firmy', '2026-11-04T14:20:00Z', 'dnes 15:20'],
    ['pět minut po půlnoci firmy jako dnešní, i když je v UTC ještě včera', '2026-11-03T23:05:00Z', 'dnes 0:05'],
    ['minutu před půlnocí firmy jako včerejší', '2026-11-03T22:59:00Z', 'út 23:59'],
    ['šest dní starou zkratkou dne', '2026-10-29T22:59:00Z', 'čt 23:59'],
    ['týden starou datem', '2026-10-28T08:38:00Z', '28. 10. 9:38'],
    ['z loňska datem s rokem', '2025-12-31T17:00:00Z', '31. 12. 2025 18:00'],
    ['z budoucna (hodiny telefonu pozadu) datem', '2026-11-05T08:00:00Z', '5. 11. 9:00'],
  ])('pražská firma ukáže zprávu %s', (_case, sent, shown) => {
    expect(messageTime(at(sent), now, 'Europe/Prague')).toBe(shown);
  });

  it.each([
    ['dnešní podle kalendáře firmy, ne Prahy', '2026-11-04T14:20:00Z', 'dnes 3:20'],
    ['před půlnocí firmy jako včerejší, i když je v Praze tentýž den', '2026-11-04T10:00:00Z', 'st 23:00'],
  ])('firma v Aucklandu ukáže zprávu %s', (_case, sent, shown) => {
    expect(messageTime(at(sent), now, 'Pacific/Auckland')).toBe(shown);
  });

  it('tutéž zprávu ukáže každá firma ve svém pásmu', () => {
    const sent = at('2026-11-04T07:30:00Z');

    expect([messageTime(sent, now, 'Europe/Prague'), messageTime(sent, now, 'America/Los_Angeles'), messageTime(sent, now, 'Pacific/Auckland')]).toEqual(['dnes 8:30', 'út 23:30', 'st 20:30']);
  });
});

describe('při změně času v pásmu firmy', () => {
  it('podzimní noc má hodinu 2:30 dvakrát a obě jsou dnešní', () => {
    const now = at('2026-10-25T12:00:00Z');

    expect([messageTime(at('2026-10-25T00:30:00Z'), now, 'Europe/Prague'), messageTime(at('2026-10-25T01:30:00Z'), now, 'Europe/Prague')]).toEqual(['dnes 2:30', 'dnes 2:30']);
  });

  it('jarní noc přeskočí z 1:59 na 3:00', () => {
    const now = at('2026-03-29T10:00:00Z');

    expect([messageTime(at('2026-03-29T00:59:00Z'), now, 'Europe/Prague'), messageTime(at('2026-03-29T01:00:00Z'), now, 'Europe/Prague')]).toEqual(['dnes 1:59', 'dnes 3:00']);
  });

  it.each([
    ['den o 25 hodinách je jeden den: zpráva z neděle je v pondělí včerejší', '2026-10-26T08:00:00Z', '2026-10-24T22:30:00Z', 'ne 0:30'],
    ['týden přes změnu času má sedm dní: přesně týden stará má datum', '2026-10-28T10:00:00Z', '2026-10-21T21:59:00Z', '21. 10. 23:59'],
    ['o minutu mladší má ještě zkratku dne', '2026-10-28T10:00:00Z', '2026-10-21T22:00:00Z', 'čt 0:00'],
  ])('%s', (_case, now, sent, shown) => {
    expect(messageTime(at(sent), at(now), 'Europe/Prague')).toBe(shown);
  });
});

describe('na přelomu roku v pásmu firmy', () => {
  /** Nový rok 2026 v 1:30 v Praze; v UTC je to pořád ještě 0:30. */
  const now = at('2026-01-01T00:30:00Z');

  it.each([
    ['po půlnoci firmy jako dnešní, i když je v UTC ještě loni', '2025-12-31T23:30:00Z', 'dnes 0:30'],
    ['ze silvestra zkratkou dne bez roku', '2025-12-31T22:59:00Z', 'st 23:59'],
    ['starší z loňska datem s rokem', '2025-12-20T10:00:00Z', '20. 12. 2025 11:00'],
  ])('zprávu %s', (_case, sent, shown) => {
    expect(messageTime(at(sent), now, 'Europe/Prague')).toBe(shown);
  });
});

describe('bez pásma firmy platí pásmo telefonu', () => {
  /** Středa 4. 11. 2026 odpoledne v časovém pásmu telefonu. */
  const now = new Date(2026, 10, 4, 16, 0);

  it.each([
    ['dnešní jako „dnes“ s časem', new Date(2026, 10, 4, 15, 20), 'dnes 15:20'],
    ['dnešní ráno s minutami na dvě místa', new Date(2026, 10, 4, 0, 5), 'dnes 0:05'],
    ['včerejší zkratkou dne', new Date(2026, 10, 3, 9, 38), 'út 9:38'],
    ['šest dní starou zkratkou dne', new Date(2026, 9, 29, 23, 59), 'čt 23:59'],
    ['týden starou datem', new Date(2026, 9, 28, 9, 38), '28. 10. 9:38'],
    ['z loňska datem s rokem', new Date(2025, 11, 31, 18, 0), '31. 12. 2025 18:00'],
  ])('zprávu %s', (_case, sent, shown) => {
    expect(messageTime(sent, now, null)).toBe(shown);
  });

  it('pásmo, které telefon nezná, aplikaci neshodí a ukáže čas telefonu', () => {
    const sent = new Date(2026, 10, 3, 9, 38);

    expect(messageTime(sent, now, 'Mars/Olympus_Mons')).toBe('út 9:38');
  });
});

describe('když `Intl` telefonu neodpoví, jak má', () => {
  const now = new Date(2026, 10, 4, 16, 0);
  const sent = new Date(2026, 10, 4, 15, 20);

  /** `Intl`, který na každý okamžik vrátí tytéž části. Každý test bere jiný název pásma: formátovač se pamatuje. */
  function phoneReturns(parts: Record<string, string>) {
    const formatter = { formatToParts: () => Object.entries(parts).map(([type, value]) => ({ type, value })) };
    vi.spyOn(Intl, 'DateTimeFormat').mockImplementation(function () {
      return formatter as unknown as Intl.DateTimeFormat;
    });
  }

  const date = { year: '2026', month: '11', day: '4' };

  afterEach(() => {
    vi.restoreAllMocks();
  });

  it('dvanáctihodinový zápis (`dayPeriod`) se nepřečte jako ráno: platí čas telefonu', () => {
    phoneReturns({ ...date, hour: '3', minute: '20', dayPeriod: 'PM' });

    expect(messageTime(sent, now, 'Test/TwelveHour')).toBe('dnes 15:20');
  });

  it('části bez čísel: platí čas telefonu', () => {
    phoneReturns({ ...date, hour: '--', minute: '20' });

    expect(messageTime(sent, now, 'Test/NotNumbers')).toBe('dnes 15:20');
  });

  it('půlnoc psanou jako 24 ukáže jako 0', () => {
    phoneReturns({ ...date, hour: '24', minute: '05' });

    expect(messageTime(sent, now, 'Test/Midnight24')).toBe('dnes 0:05');
  });
});
