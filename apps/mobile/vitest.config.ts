import { fileURLToPath } from 'node:url';
import { defineConfig } from 'vitest/config';

// Stejný alias jako `paths` v tsconfig.json: Vite tsconfig sám nečte. `resolve.tsconfigPaths`
// by převzal i mapování typů Phosphoru (`lib/typescript`), proto jen tenhle jeden alias.
export default defineConfig({
  resolve: {
    alias: { '@': fileURLToPath(new URL('./src', import.meta.url)) },
  },
});
