import { expect, it } from 'vitest';
import { badgeOf } from './statusBadges';

it('čekající zpráva řekne v odznaku, kdy odejde (#2550, T9); bez času platí slovo druhu', () => {
  expect(badgeOf({ status: 'queued', leaves: { at: '2026-11-09T07:00:00Z', spoken: 'v pondělí v 8:00' } })).toEqual({ kind: 'sending', text: 'Odejde v pondělí v 8:00' });
  expect(badgeOf({ status: 'queued' })).toEqual({ kind: 'sending' });
  expect(badgeOf({ status: 'sent' })).toBeUndefined();
  expect(badgeOf({ status: null })).toBeUndefined();
});
