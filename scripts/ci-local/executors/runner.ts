import { join } from 'node:path';
import { compose, composeProject, down, RUNNER_PROFILE } from '../compose.ts';
import { capture, run } from '../process.ts';
import { runnerService } from '../services/registry.ts';
import { bash, type ExecutorFactory } from './executor.ts';

// Job v kontejneru runneru (náhrada ubuntu-latest se setup-php, setup-node a pnpm). Kontejner
// běží po celý job jako stroj Actions, kroky do něj vstupují přes `docker compose exec`.
export const runnerExecutor: ExecutorFactory = (setup) => {
  const service = runnerService(setup.job, setup.compose);
  const project = composeProject(setup.checkout, setup.job.name, setup.override, setup.runnerImage.name);
  const exec = (...args: string[]) => compose(project, '--profile', RUNNER_PROFILE, 'exec', '-T', ...args);
  return {
    description: `kontejner ${service}, projekt Compose ${project.name}`,
    async start(log, signal) {
      await setup.runnerImage.ensure(log, signal);
      const code = await run(compose(project, '--profile', RUNNER_PROFILE, 'up', '--detach', '--wait', service), log, signal);
      if (code !== 0) throw new Error(`docker compose up ${service} skončil kódem ${code}`);
    },
    exec(command, log, signal) {
      const shell = bash(command.script);
      const env = Object.entries(command.env).flatMap(([key, value]) => ['--env', `${key}=${value}`]);
      const workdir = join(project.checkout, command.workingDirectory);
      return run(exec('--workdir', workdir, ...env, service, shell.file, ...shell.args), log, signal);
    },
    capture(script, signal) {
      return capture(exec(service, 'bash', '-c', script), signal);
    },
    stop(log) {
      return down(project, log);
    },
  };
};
