// Míra doslovnosti (režim voice): kolik slov z textu Haiku Realtime opravdu řekl. Porovnává se
// řetězec slov (malá písmena, bez interpunkce) editační vzdáleností; nejde o porozumění jazyku.
const words = (text: string): string[] =>
  text
    .toLocaleLowerCase('cs')
    .split(/[^\p{L}\p{N}]+/u)
    .filter((word) => word !== '');

export type Verbatim = { wordErrorRate: number; exact: boolean; intendedWords: number; spokenWords: number };

export function compareVerbatim(intended: string, spoken: string): Verbatim {
  const a = words(intended);
  const b = words(spoken);
  let previous = Array.from({ length: b.length + 1 }, (_, index) => index);
  for (let i = 1; i <= a.length; i++) {
    const row = [i];
    for (let j = 1; j <= b.length; j++) {
      row[j] = Math.min(previous[j]! + 1, row[j - 1]! + 1, previous[j - 1]! + (a[i - 1] === b[j - 1] ? 0 : 1));
    }
    previous = row;
  }
  const distance = previous[b.length]!;
  return {
    wordErrorRate: a.length === 0 ? (b.length === 0 ? 0 : 1) : distance / a.length,
    exact: distance === 0,
    intendedWords: a.length,
    spokenWords: b.length,
  };
}
