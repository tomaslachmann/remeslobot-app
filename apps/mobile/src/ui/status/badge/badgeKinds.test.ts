import { expect, it } from 'vitest';
import { colors, contrastRatio, minimumTextContrast } from '../../theme';
import { badgeKind, badgeKinds } from './badgeKinds';

it.each(Object.entries(badgeKinds))('odznak %s má slovo a čitelný text na svém podkladu', (_name, kind) => {
  expect(kind.label.trim()).not.toBe('');
  expect(contrastRatio(kind.look.foreground, kind.look.background)).toBeGreaterThanOrEqual(minimumTextContrast);
});

it('odznak bez slova nejde vytvořit (typová kontrola, ověřuje `tsc`)', () => {
  const look = colors.status.done;
  const unknownText: string = 'Zaplaceno';

  // @ts-expect-error Odznak bez textu: prázdné slovo typ nepustí.
  badgeKind('', null, look);
  // @ts-expect-error Obecný řetězec může být prázdný, odznak chce konkrétní slovo.
  badgeKind(unknownText, null, look);

  expect(badgeKind('Zaplaceno', 'checkCircle', look).label).toBe('Zaplaceno');
});

it('odznaky mají barvu stavu z 8a: Zaplaceno je Hotovo, Čeká na tebe a Po splatnosti jsou Pozor', () => {
  expect(badgeKinds.paid.look).toBe(colors.status.done);
  expect(badgeKinds.waitingForYou.look).toBe(colors.status.attention);
  expect(badgeKinds.overdue.look).toBe(colors.status.attention);
});
