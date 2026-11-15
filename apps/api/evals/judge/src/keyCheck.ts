import { judgeSettings } from './settings.ts';
import { notJudged, report } from './summary.ts';

// `node src/keyCheck.ts`: preflight před útratou. Ověří jen neprázdnost klíče zvoleného dodavatele (`JUDGE_PROVIDER`),
// hodnotu nikam nevypisuje. Běží bez node_modules, proto nic z téhle cesty nesmí načítat promptfoo (ADR 0045).
const summaryFile = process.env.GITHUB_STEP_SUMMARY;

try {
  const { provider } = judgeSettings(process.env);
  if (!process.env[provider.keyVariable]) {
    console.log(`::error::Chybí secret ${provider.keyVariable}, eval sada se nepustila.`);
    report(notJudged(`v GitHubu chybí secret \`${provider.keyVariable}\`; eval sada se nepustila`), summaryFile);
    process.exitCode = 1;
  }
} catch (error) {
  console.log(`::error::${error instanceof Error ? error.message : String(error)}`);
  report(notJudged(`neplatné nastavení soudce (${error instanceof Error ? error.message : String(error)}); eval sada se nepustila`), summaryFile);
  process.exitCode = 1;
}
