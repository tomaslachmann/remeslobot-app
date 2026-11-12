// Tempo řeči Azure (`?rate=`): relativní změna v procentech pro SSML `<prosody rate>`. V URL se `+` mění
// na mezeru a `%` je escape, proto stačí číslo: `rate=15` → `+15%`, `rate=-10` → `-10%` (`+15%` s escapem
// projde také). Výchozí `+15%` (zakladatel 12. 11.: 13–17 % je pro Vlastu nejlepší). Jiný tvar se odmítne při otevření hovoru.
import { settings } from '../../config/settings.ts';

const PERCENT = /^([+-]?)(\d{1,2})%?$/;

export function speechRate(value: string | null): string {
  const match = PERCENT.exec((value ?? settings.azureTts.rate).trim());
  if (match === null) throw new Error(`Tempo Azure ${value} není číslo procent (např. 15 nebo -10)`);
  return `${match[1] === '-' ? '-' : '+'}${Number(match[2])}%`;
}
