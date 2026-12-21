import { expect, it } from 'vitest';
import type { DrawerStep } from '../useSteps';
import { stepSubject } from './stepSubjects';

const revoked = (access?: string) => stepSubject({ change: 'access_revoked', command: null, message: null, proposal: null, ...(access === undefined ? {} : { access }) } as unknown as DrawerStep).title;

it('vypnutý přístup pojmenuje druh i tehdy, když ho Účet neukazuje (oznámení, přesměrování hovorů)', () => {
  expect(revoked('calendar')).toBe('Vypnutí přístupu · Kalendář');
  expect(revoked('notifications')).toBe('Vypnutí přístupu · Oznámení');
  expect(revoked('call_forwarding')).toBe('Vypnutí přístupu · Přesměrování hovorů');
});

it('starší krok bez druhu i druh nové verze serveru mají jen obecný název', () => {
  expect(revoked()).toBe('Vypnutí přístupu');
  expect(revoked('mailbox')).toBe('Vypnutí přístupu');
});
