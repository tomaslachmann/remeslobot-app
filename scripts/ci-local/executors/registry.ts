import type { Executor, ExecutorFactory, ExecutorSetup } from './executor.ts';
import { hostExecutor } from './host.ts';
import { runnerExecutor } from './runner.ts';

// Kde který job z ci.yml běží. Job compose sám řídí Docker (`docker compose up` s bind mounty
// z checkoutu), proto běží na hostiteli: z kontejneru runneru by cesty mountů neseděly.
// Ostatní joby běží v kontejneru runneru.
const executors: Record<string, ExecutorFactory> = {
  compose: hostExecutor,
};

export function executorFor(setup: ExecutorSetup): Executor {
  return (executors[setup.job.name] ?? runnerExecutor)(setup);
}
