// Poslech před a po: `node src/run/listen.ts <realtime|haiku> [after]` → data/listen/<brain>/<id>.m4a,
// v každém „před“ (Zuzana) + Vlasta s odpovědí před, „po“ + Vlasta s odpovědí po. Druhý argument vybere
// soubor odpovědí „po“ (výchozí after; after-v1 a after-v2 jsou starší verze promptu), třetí vybere tahy.
import { existsSync, mkdirSync, readFileSync } from 'node:fs';
import { announce, writeM4a } from '../audio/clip.ts';
import { speakSentences } from '../audio/speak.ts';
import { azureBilledChars } from '../azure/synthesize.ts';
import type { Answer } from '../brains/brain.ts';
import { turns } from '../turns/turns.ts';

const [brain, afterName = 'after', only] = process.argv.slice(2) as [string, string | undefined, string | undefined];
const read = (variant: string): Record<string, Answer> => {
  const file = new URL(`../../data/answers/${brain}-${variant}.json`, import.meta.url);
  return existsSync(file) ? JSON.parse(readFileSync(file, 'utf8')) : {};
};
const before = read('before');
const after = read(afterName);
const dir = new URL(`../../data/listen/${brain}/`, import.meta.url);
mkdirSync(dir, { recursive: true });
const [labelBefore, labelAfter] = [announce('před'), announce('po')];

for (const turn of turns) {
  const [old, now] = [before[turn.id], after[turn.id]];
  if (only !== undefined && !only.split(',').includes(turn.id)) continue;
  if (old === undefined || now === undefined || old.text === '' || now.text === '') continue;
  const path = new URL(`${turn.id}.m4a`, dir).pathname;
  writeM4a(path, [labelBefore, await speakSentences(old.text), labelAfter, await speakSentences(now.text)]);
  console.log(path);
}
console.log(`Azure účtované znaky celkem v běhu: ${azureBilledChars()}`);
