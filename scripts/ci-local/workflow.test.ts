import { test, type TestContext } from 'node:test';
import assert from 'node:assert/strict';
import { mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { checkActions } from './actions/registry.ts';
import { checkServices } from './services/compose-service.ts';
import { loadWorkflow, type Job } from './workflow.ts';

const ciYml = fileURLToPath(new URL('../../.github/workflows/ci.yml', import.meta.url));
const context = { baseSha: 'b'.repeat(40) };

function workflow(t: TestContext, yaml: string): string {
  const directory = mkdtempSync(join(tmpdir(), 'ci-local-workflow-'));
  t.after(() => rmSync(directory, { recursive: true, force: true }));
  const path = join(directory, 'ci.yml');
  writeFileSync(path, yaml);
  return path;
}

// Jeden job s danými kroky (YAML pod `steps:`).
function oneJob(steps: string, extra = ''): string {
  return `on: push\njobs:\n  check:\n    runs-on: ubuntu-latest\n    timeout-minutes: 5\n${extra}    steps:\n${steps}`;
}

function check(job: Job): void {
  checkActions(job);
  checkServices(job);
}

test('ci.yml repa jde lokálně celé: každá akce, vstup, služba a výraz má náhradu', () => {
  const jobs = loadWorkflow(ciYml, context);
  assert.deepEqual(
    jobs.map((job) => job.name),
    ['file-length', 'legal-texts', 'api', 'compose', 'js', 'evals-judge'],
  );
  jobs.forEach(check);
  const legal = jobs.find((job) => job.name === 'legal-texts')!;
  assert.match(legal.steps.at(-1)!.run!, new RegExp(`"${context.baseSha}"`));
});

test('runner: ubuntu-latest i štítky RunsOn vázané na běh, lokálně oba v kontejneru runneru', (t) => {
  for (const runner of ['ubuntu-latest', 'runs-on=${{ github.run_id }}/runner=2cpu-linux-x64', 'runs-on=${{ github.run_id }}/cpu=4/ram=16', 'runs-on=${{github.run_id}}/runner=2cpu-linux-x64', 'runs-on=${{ github.run_id }}/image=ubuntu24-full-x64']) {
    const [job] = loadWorkflow(workflow(t, oneJob('      - run: a\n').replace('ubuntu-latest', runner)), context);
    assert.equal(job!.name, 'check', runner);
  }
});

test('složka kroku: working-directory kroku, jinak defaults jobu, jinak kořen', (t) => {
  const path = workflow(
    t,
    oneJob('      - run: a\n      - run: b\n        working-directory: .\n', '    defaults:\n      run:\n        working-directory: apps/api\n'),
  );
  const [job] = loadWorkflow(path, context);
  assert.deepEqual(
    job!.steps.map((step) => step.workingDirectory),
    ['apps/api', '.'],
  );
  assert.equal(loadWorkflow(workflow(t, oneJob('      - run: a\n')), context)[0]!.steps[0]!.workingDirectory, '.');
});

test('podmínky if: jako stavové funkce Actions', (t) => {
  const path = workflow(t, oneJob('      - run: a\n      - if: ${{ !cancelled() }}\n        run: b\n      - if: failure()\n        run: c\n'));
  const [plain, notCancelled, onFailure] = loadWorkflow(path, context)[0]!.steps.map((step) => step.condition);
  const ok = { failed: false, cancelled: false };
  const failed = { failed: true, cancelled: false };
  const cancelled = { failed: true, cancelled: true };
  assert.deepEqual([plain!(ok), plain!(failed), plain!(cancelled)], [true, false, false]);
  assert.deepEqual([notCancelled!(ok), notCancelled!(failed), notCancelled!(cancelled)], [true, true, false]);
  assert.deepEqual([onFailure!(ok), onFailure!(failed), onFailure!(cancelled)], [false, true, false]);
});

test('jméno kroku: name, jinak první řádek run, jinak uses', (t) => {
  const path = workflow(t, oneJob('      - name: Pojmenovaný\n        run: a\n      - run: |\n          první\n          druhý\n      - uses: actions/checkout@v4\n'));
  assert.deepEqual(
    loadWorkflow(path, context)[0]!.steps.map((step) => step.label),
    ['Pojmenovaný', 'první', 'actions/checkout@v4'],
  );
});

test('co lokální CI neumí, je chyba se jménem místa, ne tichý přeskok', async (t) => {
  const current = readFileSync(ciYml, 'utf8');
  const cases: [string, string, RegExp][] = [
    ['jiný spouštěč filtru', current.replace("if: github.event_name == 'pull_request'", "if: github.event_name == 'push'"), /jobs\.changes: lokální CI zná jen filtr/],
    ['výstup filtru navíc', current.replace('    outputs:\n', '    outputs:\n      extra: true\n'), /jobs\.changes: lokální CI zná jen filtr/],
    ['chybějící výstup filtru', current.replace('      api: ${{ steps.paths.outputs.api }}\n', ''), /jobs\.changes: lokální CI zná jen filtr/],
    ['jiný výstup filtru', current.replace('steps.paths.outputs.api', 'steps.paths.outputs.other'), /jobs\.api: lokální CI nezná tuto vazbu/],
    ['jiná závislost filtrovaného jobu', current.replace('needs: changes', 'needs: file-length'), /jobs\.api: lokální CI nezná tuto vazbu/],
    ['jiná podmínka filtrovaného jobu', current.replace("needs.changes.outputs.api != 'false'", "needs.changes.outputs.api == 'true'"), /jobs\.api: lokální CI nezná tuto vazbu/],
    ['neznámý klíč kroku', oneJob('      - run: a\n        continue-on-error: true\n'), /steps\[0\]: lokální CI nezná continue-on-error/],
    ['neznámý výraz', oneJob('      - run: echo ${{ secrets.TOKEN }}\n'), /nezná výraz \$\{\{ secrets\.TOKEN \}\}/],
    ['neznámá podmínka', oneJob('      - if: github.ref == \'main\'\n        run: a\n'), /nezná podmínku/],
    ['neznámý klíč jobu', oneJob('      - run: a\n', '    strategy: {}\n'), /jobs\.check: lokální CI nezná strategy/],
    ['jiný runner', oneJob('      - run: a\n').replace('ubuntu-latest', 'macos-latest'), /umí jen ubuntu-latest a štítky RunsOn.*„macos-latest“/],
    ['self-hosted bez RunsOn', oneJob('      - run: a\n').replace('ubuntu-latest', 'self-hosted'), /umí jen ubuntu-latest/],
    ['RunsOn bez štítků', oneJob('      - run: a\n').replace('ubuntu-latest', 'runs-on=${{ github.run_id }}'), /umí jen ubuntu-latest/],
    ['RunsOn s obrazem Windows', oneJob('      - run: a\n').replace('ubuntu-latest', 'runs-on=${{ github.run_id }}/image=windows25-full-x64'), /jen linuxové runnery, štítek RunsOn „image=windows25-full-x64“ není Linux/],
    ['RunsOn s runnerem macOS', oneJob('      - run: a\n').replace('ubuntu-latest', 'runs-on=${{ github.run_id }}/cpu=4/runner=macos-arm64'), /štítek RunsOn „runner=macos-arm64“ není Linux/],
    ['runner jako objekt', oneJob('      - run: a\n').replace('ubuntu-latest', '{ group: large }'), /ne „\{"group":"large"\}“/],
    ['RunsOn bez run_id', oneJob('      - run: a\n').replace('ubuntu-latest', 'runs-on=123/runner=2cpu-linux-x64'), /umí jen ubuntu-latest/],
    ['bez timeout-minutes', oneJob('      - run: a\n').replace('    timeout-minutes: 5\n', ''), /timeout-minutes/],
    ['run i uses', oneJob('      - run: a\n        uses: actions/checkout@v4\n'), /právě jedno z run a uses/],
    ['klíč workflow', `env:\n  A: b\n${oneJob('      - run: a\n')}`, /nezná env/],
  ];
  for (const [name, yaml, error] of cases) {
    await t.test(name, (t) => assert.throws(() => loadWorkflow(workflow(t, yaml), context), error));
  }
});

test('neznámá akce, vstup akce nebo volba služby shodí ověření před během', async (t) => {
  const cases: [string, string, RegExp][] = [
    ['akce', oneJob('      - uses: actions/cache@v4\n'), /steps\[0\]: lokální CI nezná akci actions\/cache@v4/],
    ['vstup', oneJob('      - uses: actions/setup-node@v4\n        with:\n          registry-url: x\n'), /nezná vstup registry-url/],
    ['volba služby', oneJob('      - run: a\n', '    services:\n      db:\n        image: postgres\n        options: --health-cmd "x" --memory 1g\n'), /nezná volbu --memory/],
    ['port služby', oneJob('      - run: a\n', '    services:\n      db:\n        image: postgres\n        ports: ["15432:5432"]\n'), /stejný port/],
    ['dvě služby', oneJob('      - run: a\n', '    services:\n      a:\n        image: x\n      b:\n        image: y\n'), /nejvýš jednu službu/],
  ];
  for (const [name, yaml, error] of cases) {
    await t.test(name, (t) => assert.throws(() => loadWorkflow(workflow(t, yaml), context).forEach(check), error));
  }
});

test('concurrency z ci.yml lokální CI přijme a ignoruje', (t) => {
  const yaml = `concurrency:\n  group: x\n  cancel-in-progress: true\n${oneJob('      - run: a\n')}`;
  assert.deepEqual(
    loadWorkflow(workflow(t, yaml), context).map((job) => job.name),
    ['check'],
  );
});

test('job integration se lokálně vynechá, jen když na Actions běží mimo PR a push', (t) => {
  const yaml = (condition: string) => `${oneJob('      - run: a\n')}  integration:\n    if: ${condition}\n    strategy: {}\n`;
  const jobs = loadWorkflow(workflow(t, yaml("${{ github.event_name != 'pull_request' && github.event_name != 'push' }}")), context);
  assert.deepEqual(jobs.map((job) => job.name), ['check']);
  assert.throws(() => loadWorkflow(workflow(t, yaml('always()')), context), /vynechá jen job mimo PR a push/);
});
