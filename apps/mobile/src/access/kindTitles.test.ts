import { expect, it } from 'vitest';
import { accessKindOf } from '@/account/accessGrants/kinds/accessKinds';
import { accessKindTitle, accessKindTitles } from './kindTitles';

it('název druhu zná i druh, který Účet neukazuje; neznámý druh nemá nic', () => {
  expect(accessKindTitle('call_forwarding')).toBe('Přesměrování hovorů');
  expect(accessKindTitle('notifications')).toBe('Oznámení');
  expect(accessKindTitle('mailbox')).toBeUndefined();
  expect(accessKindTitle('toString')).toBeUndefined();
});

it('druhy Účtu berou název z téže definice a povolit z Účtu jde právě kalendář a kontakty (stejně jako grantsOnCard na serveru)', () => {
  const inAccount = Object.keys(accessKindTitles).flatMap((name) => accessKindOf(name) ?? []);

  expect(inAccount.map((module) => [module.name, module.title])).toEqual([['calendar', 'Kalendář'], ['contacts', 'Kontakty']]);
  expect(inAccount.filter((module) => module.permission !== undefined).map((module) => module.name)).toEqual(['calendar', 'contacts']);
});
