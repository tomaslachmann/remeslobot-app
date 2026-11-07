import { main } from './main.ts';

// `node src/run.ts <export.judgments.json> <verdikty.json>`; logika i testy jsou v main.ts.
process.exitCode = await main(process.argv.slice(2), process.env);
