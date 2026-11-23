import type { Action } from './action.ts';

// PHP je v image runneru (image API z apps/api/Dockerfile). Ověří se verze, rozšíření,
// hodnoty z ini-values (image je nastavuje stejně, #504) a to, že neběží coverage (xdebug ani pcov).
export const setupPhp: Action = {
  uses: 'shivammathur/setup-php@v2',
  inputs: ['php-version', 'extensions', 'ini-values', 'coverage'],
  async run(inputs, { executor, log, signal }) {
    const version = await executor.capture('php -r \'echo PHP_MAJOR_VERSION, ".", PHP_MINOR_VERSION;\'', signal);
    if (version !== inputs['php-version']) throw new Error(`setup-php: runner má PHP ${version}, ci.yml chce ${inputs['php-version'] ?? '?'}`);
    const modules = new Set((await executor.capture('php -m', signal)).split('\n').map((line) => line.trim().toLowerCase()));
    const wanted = (inputs.extensions ?? '').split(',').map((name) => name.trim().toLowerCase()).filter(Boolean);
    const missing = wanted.filter((name) => !modules.has(name));
    if (missing.length) throw new Error(`setup-php: runneru chybí rozšíření ${missing.join(', ')}`);
    const ini = (inputs['ini-values'] ?? '').split(',').map((pair) => pair.trim()).filter(Boolean);
    for (const pair of ini) {
      const [name, wanted] = pair.split('=').map((part) => part.trim());
      if (!name || !/^[a-z0-9_.]+$/.test(name) || wanted === undefined) throw new Error(`setup-php: ini-values má neplatnou položku ${pair}`);
      const actual = await executor.capture(`php -r 'echo ini_get("${name}");'`, signal);
      if (actual !== wanted) throw new Error(`setup-php: runner má ${name}=${actual}, ci.yml chce ${wanted}`);
    }
    if (inputs.coverage !== 'none') throw new Error('setup-php: lokální CI umí jen coverage: none');
    const coverage = ['xdebug', 'pcov'].filter((name) => modules.has(name));
    if (coverage.length) throw new Error(`setup-php: runner má zapnuté ${coverage.join(', ')}, ci.yml chce coverage: none`);
    log.write(`PHP ${version} s rozšířeními ${wanted.join(', ')}.\n`);
  },
};
