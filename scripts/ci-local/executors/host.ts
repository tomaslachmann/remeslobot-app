import { join } from 'node:path';
import { composeProject, down } from '../compose.ts';
import { capture, run } from '../process.ts';
import { bash, type ExecutorFactory } from './executor.ts';

// Job na hostiteli: kroky jobu, který sám řídí Docker (`docker compose up`). Docker CLI míří
// přes COMPOSE_PROJECT_NAME a COMPOSE_FILE do izolovaného projektu s override bez portů.
export const hostExecutor: ExecutorFactory = (setup) => {
  if (Object.keys(setup.job.services).length) throw new Error(`jobs.${setup.job.name}: služby umí jen runner v kontejneru.`);
  const project = composeProject(setup.checkout, setup.job.name, setup.override, setup.runnerImage.name);
  return {
    description: `hostitel, projekt Compose ${project.name}`,
    async start() {},
    exec(command, log, signal) {
      const env = { ...project.env, CI: 'true', ...command.env };
      return run({ ...bash(command.script), cwd: join(project.checkout, command.workingDirectory), env }, log, signal);
    },
    capture(script, signal) {
      return capture({ file: 'bash', args: ['-c', script], cwd: project.checkout, env: project.env }, signal);
    },
    stop(log) {
      return down(project, log);
    },
  };
};
