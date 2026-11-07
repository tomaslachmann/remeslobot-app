import { notJudged, report } from './summary.ts';

// `node src/notJudged.ts <důvod>`: stejný text „neposouzeno“ pro kroky workflow, když spadla instalace
// nebo test. Běží i bez node_modules, proto nic z téhle cesty nesmí za běhu načítat promptfoo.
report(notJudged(process.argv[2] ?? 'soudce nedoběhl'), process.env.GITHUB_STEP_SUMMARY);
