import { expect, it } from 'vitest';
import { accessKindOf } from '@/account/accessGrants/kinds/accessKinds';
import { accessKindTitle, accessKindTitles } from '@/access/AccessKind';
import { defaultAssistant } from '@/ui/identity/assistant/assistantIdentity';
import type { DrawerStep } from '../useSteps';
import { stepSubject } from './stepSubjects';

const revoked = (access?: string) => stepSubject({ change: 'access_revoked', command: null, message: null, proposal: null, ...(access === undefined ? {} : { access }) } as unknown as DrawerStep, defaultAssistant).title;

it('vypnutý přístup pojmenuje druh i tehdy, když ho Účet neukazuje (přesměrování hovorů)', () => {
  expect(revoked('calendar')).toBe('Vypnutí přístupu · Kalendář');
  expect(revoked('notifications')).toBe('Vypnutí přístupu · Oznámení');
  expect(revoked('call_forwarding')).toBe('Vypnutí přístupu · Přesměrování hovorů');
});

it('starší krok bez druhu i druh nové verze serveru mají jen obecný název', () => {
  expect(revoked()).toBe('Vypnutí přístupu');
  expect(revoked('mailbox')).toBe('Vypnutí přístupu');
});

it('krok exportu má vlastní název a ikonu stažení, ne „Krok“ (#71)', () => {
  const exported = { change: 'data_exported', command: null, message: null, proposal: null } as unknown as DrawerStep;

  expect(stepSubject(exported, defaultAssistant)).toEqual({ title: 'Připravila jsem export', icon: 'downloadLine' });
});

it('název druhu zná i druh, který Účet neukazuje; neznámý druh nemá nic', () => {
  expect(accessKindTitle('call_forwarding')).toBe('Přesměrování hovorů');
  expect(accessKindTitle('notifications')).toBe('Oznámení');
  expect(accessKindTitle('mailbox')).toBeUndefined();
  expect(accessKindTitle('toString')).toBeUndefined();
});

it('druhy Účtu berou název z téže definice a povolit z Účtu jde právě oznámení, kalendář a kontakty (stejně jako grantsOnCard na serveru)', () => {
  const inAccount = Object.keys(accessKindTitles).flatMap((name) => accessKindOf(name) ?? []);

  expect(inAccount.map((module) => [module.name, module.title])).toEqual([['calendar', 'Kalendář'], ['contacts', 'Kontakty'], ['notifications', 'Oznámení']]);
  expect(inAccount.filter((module) => module.permission !== undefined).map((module) => module.name)).toEqual(['calendar', 'contacts', 'notifications']);
});
