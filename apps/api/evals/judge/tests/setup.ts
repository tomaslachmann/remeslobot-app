import { mkdtempSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';

// Promptfoo čte PROMPTFOO_CONFIG_DIR při načtení modulu, proto preload před testy (`pnpm test`):
// databáze běhů zůstane v dočasné složce, ne v domovské.
const configDir = mkdtempSync(join(tmpdir(), 'promptfoo-test-'));
process.env.PROMPTFOO_CONFIG_DIR = configDir;
process.once('exit', () => rmSync(configDir, { recursive: true, force: true }));
