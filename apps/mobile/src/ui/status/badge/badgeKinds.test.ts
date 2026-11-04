import { expect, it } from 'vitest';
import { colors } from '../../theme';
import { badgeKind } from './badgeKinds';

it('odznak bez slova nejde vytvořit (typová kontrola, ověřuje `tsc`)', () => {
  const look = colors.status.done;
  const unknownText: string = 'Zaplaceno';
  // @ts-expect-error Odznak bez textu: prázdné slovo typ nepustí.
  badgeKind('', null, look);
  // @ts-expect-error Obecný řetězec může být prázdný, odznak chce konkrétní slovo.
  badgeKind(unknownText, null, look);

  expect(badgeKind('Zaplaceno', 'checkCircle', look).label).toBe('Zaplaceno');
});
