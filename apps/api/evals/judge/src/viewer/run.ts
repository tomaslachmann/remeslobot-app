import { main } from './viewer.ts';

// `node src/viewer/run.ts <id běhu> [port]`; logika i testy jsou ve viewer.ts.
process.exitCode = await main(process.argv.slice(2), process.env);
