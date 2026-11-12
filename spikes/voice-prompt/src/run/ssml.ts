// Varianta b): odpovědi „ssml“ projdou whitelistem (src/ssml/whitelist.ts), po větách jdou do Azure a ověří
// se, že je přijme (HTTP 200). `node src/run/ssml.ts <realtime|haiku> id,id…` → data/listen/<brain>/<id>-ssml.m4a.
// Bez seznamu tahů jen statistika značek přes všechny odpovědi (bez syntézy).
import { readFileSync } from 'node:fs';
import { writeM4a } from '../audio/clip.ts';
import { sentencesOf, speakFragments } from '../audio/speak.ts';
import { azureBilledChars } from '../azure/synthesize.ts';
import type { Answer } from '../brains/brain.ts';
import { checkSsml } from '../ssml/whitelist.ts';

const [brain, only] = process.argv.slice(2) as [string, string | undefined];
const answers: Record<string, Answer> = JSON.parse(readFileSync(new URL(`../../data/answers/${brain}-ssml.json`, import.meta.url), 'utf8'));

for (const [id, answer] of Object.entries(answers)) {
  const checks = sentencesOf(answer.text).map(checkSsml);
  const tags = checks.reduce((sum, check) => sum + check.tags, 0);
  const problems = checks.flatMap((check) => check.problems);
  if (!only?.split(',').includes(id)) {
    if (tags > 0) console.log(`${id} značek ${tags}${problems.length ? `, odmítnuto: ${problems.join('; ')}` : ''}`);
    continue;
  }
  try {
    const pcm = await speakFragments(checks.map((check) => check.fragment));
    writeM4a(new URL(`../../data/listen/${brain}/${id}-ssml.m4a`, import.meta.url).pathname, [pcm]);
    console.log(`${id} Azure OK, značek ${tags}, platné ${checks.every((check) => check.valid)} ${problems.join('; ')}`);
  } catch (error) {
    console.log(`${id} Azure CHYBA ${(error as Error).message}`);
  }
}
console.log(`Azure znaky: ${azureBilledChars()}`);
