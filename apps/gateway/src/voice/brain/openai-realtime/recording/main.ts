// Nahraje jednu skutečnou relaci OpenAI Realtime pro kontraktové testy adaptéru (#251). STOJÍ PENÍZE,
// pouští se jen ručně přes .github/workflows/record-realtime-events.yml.
import { record } from './record.ts';
import { model } from './scenario.ts';

const apiKey = process.env.OPENAI_API_KEY?.trim();
const file = process.argv[2];
if (!apiKey) throw new Error('Chybí OPENAI_API_KEY.');
if (!file) throw new Error('Chybí cesta k souboru nahrávky.');

const problems = await record(`wss://api.openai.com/v1/realtime?model=${model}`, apiKey, file, (line) => console.log(line));
for (const problem of problems) console.error(problem);
if (problems.length > 0) process.exitCode = 1;
