// Mění oddíl a) to, co Haiku dělá s nástroji? `node src/run/tool-check.ts <počet> id,id…`: každý tah
// N× s promptem před a po (Haiku, levné), počty volání nástrojů na stdout. Jen kontrola, nic neukládá.
import { haikuBrain } from '../brains/haiku.ts';
import { instructionsFor, type Variant } from '../prompts.ts';
import { turns } from '../turns/turns.ts';

const [count, ids] = process.argv.slice(2) as [string, string];
const brain = haikuBrain();
let spent = 0;
for (const turn of turns.filter((candidate) => ids.split(',').includes(candidate.id))) {
  for (const variant of ['before', 'after'] as Variant[]) {
    const runs: string[] = [];
    for (let run = 0; run < Number(count); run++) {
      const answer = await brain.answer(turn, instructionsFor(variant, turn));
      spent += answer.costUsd;
      runs.push(answer.tools.join('+') || '–');
    }
    console.log(`${turn.id} ${variant.padEnd(6)} ${runs.join(' | ')}`);
  }
}
console.log(`Haiku: ${spent.toFixed(4)} $`);
