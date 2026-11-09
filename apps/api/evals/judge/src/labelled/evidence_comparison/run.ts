import { evidenceComparisonMain } from './main.ts';

// `node src/labelled/evidence_comparison/run.ts <sada.json> <verdikty.json>`; logika i testy jsou v main.ts.
process.exitCode = await evidenceComparisonMain(process.argv.slice(2), process.env);
