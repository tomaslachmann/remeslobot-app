import { execFileSync } from 'node:child_process';
import { existsSync, readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { repoRoot, report } from './shared/repo.ts';

// Seznam testů, které slepý fake model zatím neprojdou (#1661), se smí jen zkracovat: nový test na něj
// nepatří, opraví se nebo řekne `BlindFake::knows($id, 'důvod')`. Soubor je objekt „soubor testu od
// apps/api → důvod s TODO(#N)“. Tady se hlídá, že každá položka má existující soubor a důvod s ticketem,
// a že oproti základní revizi počet položek na ticket nevzrostl. Přenos téže cesty na jiný ticket je
// povolený: cesta ze základu se počítá k ticketu ze základu, takže přenos novou výjimku nepřidá.
// Použití: node scripts/check-blind-fake-exceptions.ts <základní revize> [kořen repa]
const LIST = 'apps/api/tests/blind-fake-exceptions.json';

const [base, rootArg] = process.argv.slice(2);
const repo = repoRoot(rootArg);

if (!base) {
  console.error('Chybí základní revize (první argument).');
  process.exit(1);
}

function parse(text: string, where: string): Record<string, string> {
  const list: unknown = JSON.parse(text);
  if (!list || Array.isArray(list) || typeof list !== 'object') throw new Error(`${where}: očekáván objekt souborů testů a důvodů`);
  return list as Record<string, string>;
}

const current = parse(readFileSync(resolve(repo, LIST), 'utf8'), LIST);
const problems: string[] = [];

for (const [file, reason] of Object.entries(current)) {
  if (!existsSync(resolve(repo, 'apps/api', file))) problems.push(`${file}: test na seznamu výjimek neexistuje; položku smaž.`);
  if (typeof reason !== 'string' || !/TODO\(#\d+\)/.test(reason)) problems.push(`${file}: důvod musí obsahovat TODO(#N) s ticketem, který test opraví.`);
}

if (/^0+$/.test(base)) {
  console.log('Základní revize není (nová větev), seznam se s ničím neporovnává.');
} else {
  try {
    execFileSync('git', ['cat-file', '-e', `${base}^{commit}`], { cwd: repo, stdio: 'ignore' });
  } catch {
    console.error(`Revize ${base} v repu není; v CI je potřeba checkout s historií (fetch-depth: 0).`);
    process.exit(1);
  }
  let published: Record<string, string> | null = null;
  try {
    published = parse(execFileSync('git', ['show', `${base}:${LIST}`], { cwd: repo, encoding: 'utf8', stdio: ['ignore', 'pipe', 'ignore'] }), base);
  } catch (error) {
    // Chyba gitu (seznam v revizi není) má návratový kód; chyba parsování ne.
    if ((error as { status?: unknown }).status === undefined) throw error;
  }
  if (published === null) {
    console.log(`V ${base} seznam výjimek ještě není, vzniká teď.`);
  } else {
    // Počet položek na ticket nesmí růst. Přejmenování souboru počet nemění; rozdělení souboru ho zvedne,
    // takže aspoň jedna část musí být opravená (na seznam nepatří).
    // Přenos (#1689): cesta, která v základu na seznamu byla, se počítá k ticketu ze základu, i když teď
    // odkazuje na jiný. Přenos tak nový ticket nezvedne; novou cestu jím přidat nejde.
    const ticketOf = (reason: unknown) => /TODO\(#(\d+)\)/.exec(String(reason))?.[1] ?? '?';
    const count = (list: Record<string, string>, baseList: Record<string, string>) => {
      const counts = new Map<string, number>();
      for (const [file, reason] of Object.entries(list)) {
        const ticket = ticketOf(file in baseList ? baseList[file] : reason);
        counts.set(ticket, (counts.get(ticket) ?? 0) + 1);
      }
      return counts;
    };
    // Pojistka vedle kontroly po ticketech: celý seznam nesmí růst, ať se tickety počítají jakkoli.
    const total = Object.keys(current).length;
    const totalBefore = Object.keys(published).length;
    if (total > totalBefore) problems.push(`Na seznamu výjimek slepého fake modelu je ${total} položek, v ${base} jich bylo ${totalBefore}; seznam nesmí růst.`);
    const before = count(published, published);
    for (const [ticket, now] of count(current, published)) {
      const was = before.get(ticket) ?? 0;
      if (now > was) problems.push(`TODO(#${ticket}): na seznamu výjimek slepého fake modelu je ${now} položek, v ${base} jich bylo ${was}; seznam nesmí růst. Při rozdělení nebo přejmenování souboru oprav test, nebo použij BlindFake::knows($id, 'důvod').`);
    }
  }
}
report(problems, 'Seznam výjimek slepého fake modelu se nerozrostl.');
