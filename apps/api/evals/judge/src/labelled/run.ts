import { labelledMain } from './main.ts';

// `node src/labelled/run.ts <sada.json> <verdikty.json>`; logika i testy jsou v main.ts.
process.exitCode = await labelledMain(process.argv.slice(2), process.env);
