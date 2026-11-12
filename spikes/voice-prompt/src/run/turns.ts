// Vygeneruje odpovědi Báry pro tahy z turns.ts: `node src/run/turns.ts <realtime|haiku> <before|after|ssml> [id,id…]`.
// Výsledky (text, nástroje, cena) do data/answers/<brain>-<variant>.json (doplňuje, nepřepisuje jiné tahy).
// Hlídá rozpočet: Realtime se zastaví nad 0,45 $ za běh, Haiku nad 0,25 $.
import { existsSync, mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import type { Answer, Brain } from '../brains/brain.ts';
import { haikuBrain } from '../brains/haiku.ts';
import { realtimeTextBrain } from '../brains/realtime-text.ts';
import { instructionsFor, variants, type Variant } from '../prompts.ts';
import { turns } from '../turns/turns.ts';

const [brainName, variant, only] = process.argv.slice(2) as [string, Variant, string | undefined];
if (!variants.includes(variant)) throw new Error(`Varianta ${variant} (${variants.join(', ')})`);
const limitUsd = brainName === 'realtime' ? 0.45 : 0.25;
const brain: Brain = brainName === 'realtime' ? await realtimeTextBrain() : haikuBrain();

const dir = new URL('../../data/answers/', import.meta.url);
mkdirSync(dir, { recursive: true });
const file = new URL(`${brainName}-${variant}.json`, dir);
const answers: Record<string, Answer> = existsSync(file) ? JSON.parse(readFileSync(file, 'utf8')) : {};
const selected = only ? turns.filter((turn) => only.split(',').includes(turn.id)) : turns;

let spent = 0;
try {
  for (const turn of selected) {
    if (spent > limitUsd) throw new Error(`Strop ${limitUsd} $ překročen (${spent.toFixed(4)} $)`);
    const answer = await brain.answer(turn, instructionsFor(variant, turn));
    spent += answer.costUsd;
    answers[turn.id] = answer;
    writeFileSync(file, JSON.stringify(answers, null, 2));
    console.log(`${turn.id} [${answer.tools.join(', ')}] ${answer.costUsd.toFixed(4)} $ | ${answer.text}`);
  }
} finally {
  brain.close();
  console.log(`${brain.name} ${variant}: ${spent.toFixed(4)} $`);
}
