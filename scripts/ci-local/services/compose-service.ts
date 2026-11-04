import type { Job } from '../workflow.ts';
import { healthcheck } from './health-options.ts';

// Služba jobu z ci.yml (`services:`) jako služba Compose (#402): přesně image, env
// a healthcheck z ci.yml, bez volume a init skriptů z docker-compose.yml. Runner s ní sdílí síť,
// takže ji jako na Actions vidí na 127.0.0.1 na portu z `ports`.
export const SERVICE = 'ci-service';
export const RUNNER_WITH_SERVICE = 'ci-runner-service';
const PLAIN_RUNNER = 'ci-runner';

function checkPorts(ports: string[], where: string): void {
  for (const port of ports) {
    const [host, container] = port.split(':');
    // Ve sdílené síti runner vidí port kontejneru; na Actions mapovaný port hostitele.
    if (container === undefined || host !== container || !/^\d+$/.test(host)) {
      throw new Error(`${where}.ports: lokální CI umí jen stejný port na hostiteli i v kontejneru („5432:5432“), ne „${port}“.`);
    }
  }
}

// Služba Compose a runner pro job; bez služby jen jméno runneru. `override` je cesta
// k docker/ci-local/compose.yml, ze kterého runner dědí.
export function serviceCompose(job: Job, override: string): { runner: string; file?: object } {
  const entries = Object.entries(job.services);
  if (entries.length > 1) throw new Error(`jobs.${job.name}.services: lokální CI umí nejvýš jednu službu na job.`);
  const [name, service] = entries[0] ?? [];
  if (!name || !service) return { runner: PLAIN_RUNNER };
  const where = `jobs.${job.name}.services.${name}`;
  checkPorts(service.ports, where);
  const health = healthcheck(service.options, where);
  return {
    runner: RUNNER_WITH_SERVICE,
    file: {
      services: {
        [SERVICE]: { image: service.image, environment: service.env, profiles: ['ci-local'], ...(health ? { healthcheck: health } : {}) },
        [RUNNER_WITH_SERVICE]: {
          extends: { file: override, service: PLAIN_RUNNER },
          profiles: ['ci-local'],
          network_mode: `service:${SERVICE}`,
          depends_on: { [SERVICE]: { condition: health ? 'service_healthy' : 'service_started' } },
        },
      },
    },
  };
}

// Ověření před během: služba jde přeložit.
export function checkServices(job: Job): void {
  serviceCompose(job, 'docker/ci-local/compose.yml');
}
