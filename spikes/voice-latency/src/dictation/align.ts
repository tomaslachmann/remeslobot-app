// Editační vzdálenost po slovech (WER) a rozpis změn slov mezi dvěma po sobě zobrazenými texty (stabilita).
export function wordDistance(a: readonly string[], b: readonly string[]): number {
  let previous = Array.from({ length: b.length + 1 }, (_, j) => j);
  for (let i = 1; i <= a.length; i++) {
    const current = [i];
    for (let j = 1; j <= b.length; j++) {
      current[j] = Math.min(previous[j]! + 1, current[j - 1]! + 1, previous[j - 1]! + (a[i - 1] === b[j - 1] ? 0 : 1));
    }
    previous = current;
  }
  return previous[b.length]!;
}

/** Které indexy slov z `before` se v `after` změnily nebo zmizely (nejlevnější zarovnání). */
export function changedIndexes(before: readonly string[], after: readonly string[]): number[] {
  const rows = before.length + 1;
  const cols = after.length + 1;
  const d: number[][] = Array.from({ length: rows }, (_, i) => Array.from({ length: cols }, (_, j) => (i === 0 ? j : j === 0 ? i : 0)));
  for (let i = 1; i < rows; i++) {
    for (let j = 1; j < cols; j++) {
      d[i]![j] = Math.min(d[i - 1]![j]! + 1, d[i]![j - 1]! + 1, d[i - 1]![j - 1]! + (before[i - 1] === after[j - 1] ? 0 : 1));
    }
  }
  const changed: number[] = [];
  let i = before.length;
  let j = after.length;
  while (i > 0 || j > 0) {
    if (i > 0 && j > 0 && d[i]![j]! === d[i - 1]![j - 1]! + (before[i - 1] === after[j - 1] ? 0 : 1)) {
      if (before[i - 1] !== after[j - 1]) changed.push(i - 1);
      i--;
      j--;
    } else if (i > 0 && d[i]![j]! === d[i - 1]![j]! + 1) {
      changed.push(i - 1);
      i--;
    } else {
      j--;
    }
  }
  return changed.sort((x, y) => x - y);
}
