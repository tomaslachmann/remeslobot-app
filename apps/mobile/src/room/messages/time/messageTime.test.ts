import { expect, it } from 'vitest';
import { messageTime } from './messageTime';

/** Středa 4. 11. 2026 odpoledne v časovém pásmu telefonu. */
const now = new Date(2026, 10, 4, 16, 0);

it.each([
  ['dnešní jako „dnes“ s časem', new Date(2026, 10, 4, 15, 20), 'dnes 15:20'],
  ['dnešní ráno s minutami na dvě místa', new Date(2026, 10, 4, 0, 5), 'dnes 0:05'],
  ['včerejší zkratkou dne', new Date(2026, 10, 3, 9, 38), 'út 9:38'],
  ['šest dní starou zkratkou dne', new Date(2026, 9, 29, 23, 59), 'čt 23:59'],
  ['týden starou datem', new Date(2026, 9, 28, 9, 38), '28. 10. 9:38'],
  ['z loňska datem s rokem', new Date(2025, 11, 31, 18, 0), '31. 12. 2025 18:00'],
])('zprávu %s', (_case, at, shown) => {
  expect(messageTime(at, now)).toBe(shown);
});
