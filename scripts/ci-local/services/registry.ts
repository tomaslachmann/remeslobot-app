import type { ComposeService } from '../compose.ts';
import type { Job } from '../workflow.ts';
import { postgres } from './postgres.ts';
import type { ServiceMapping } from './service-mapping.ts';

const mappings: Record<string, ServiceMapping> = Object.fromEntries([postgres].map((mapping) => [mapping.name, mapping]));

// Runner bez služeb.
const PLAIN_RUNNER = 'ci-runner';

// Neznámá služba nebo jejich kombinace je chyba ještě před během.
export function checkServices(job: Job): void {
  const names = Object.keys(job.services);
  const unknown = names.filter((name) => !mappings[name]);
  if (unknown.length) throw new Error(`jobs.${job.name}.services: lokální CI nezná službu ${unknown.join(', ')} (doplň ji do scripts/ci-local/services).`);
  if (names.length > 1) throw new Error(`jobs.${job.name}.services: lokální CI umí nejvýš jednu službu na job.`);
}

// Služba runneru pro job; služby jobu napřed porovná s docker-compose.yml.
export function runnerService(job: Job, compose: Record<string, ComposeService>): string {
  checkServices(job);
  const [name, service] = Object.entries(job.services)[0] ?? [];
  if (!name || !service) return PLAIN_RUNNER;
  const mapping = mappings[name]!;
  mapping.verify(service, compose);
  return mapping.runnerService;
}
