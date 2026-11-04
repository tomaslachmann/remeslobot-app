// Volby healthchecku služby z ci.yml (`options:` se předávají `docker create`) jako healthcheck
// Compose. Jiná volba je chyba, ne tichý přeskok.
const healthOptions: Record<string, (value: string) => [string, unknown]> = {
  'health-cmd': (value) => ['test', ['CMD-SHELL', value]],
  'health-interval': (value) => ['interval', value],
  'health-timeout': (value) => ['timeout', value],
  'health-start-period': (value) => ['start_period', value],
  'health-retries': (value) => ['retries', Number(value)],
};

// `--volba hodnota`, hodnota případně v uvozovkách.
const OPTION = /--([a-z-]+)[ =]("[^"]*"|'[^']*'|[^\s"']+)\s*/g;

export function healthcheck(options: string | undefined, where: string): Record<string, unknown> | undefined {
  if (options === undefined) return undefined;
  const text = options.trim();
  const matches = [...text.matchAll(OPTION)];
  // Volby musí pokrýt celý text; cokoli mezi nimi je volba, které lokální CI nerozumí.
  if (matches.reduce((length, match) => length + match[0].length, 0) !== text.length) {
    throw new Error(`${where}.options: lokální CI rozumí jen volbám --health-* s hodnotou.`);
  }
  return Object.fromEntries(
    matches.map(([, name = '', value = '']) => {
      const translate = healthOptions[name];
      if (!translate) throw new Error(`${where}.options: lokální CI nezná volbu --${name} (doplň ji do scripts/ci-local/services/health-options.ts).`);
      return translate(value.replace(/^(["'])(.*)\1$/, '$2'));
    }),
  );
}
