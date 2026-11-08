import type { LineMark } from './lineKind';
import { lineKinds } from './lineKinds';

/** Váha kousku textu ve větě; vzhled drží `Runs`. */
export type Emphasis = 'plain' | 'strong';

/** Kousek textu jedné váhy, bez značek. */
export type TextRun = { readonly text: string; readonly emphasis: Emphasis };

const strongMark = '**';

/** Značka tučného se musí dotýkat textu: „2 ** 3“ ani „***“ tučné nezačnou a zůstanou, jak jsou. */
const touchesText = (neighbor: string | undefined) => neighbor !== undefined && neighbor.trim() !== '' && neighbor !== '*';

/**
 * Text bez značek tučného, rozdělený podle váhy. Tučné, které se neuzavřelo, platí do konce řádku:
 * ze streamu chodí věta po kouscích a uzavírací značka teprve přijde (nebo ji useknul konec odpovědi).
 * Hvězdičky proto nejsou vidět ani uprostřed psaní a slovo se po uzavření nepřekreslí.
 */
export function inlineRuns(line: string): readonly TextRun[] {
  const runs: TextRun[] = [];
  let strong = false;
  let from = 0;
  const push = (text: string) => {
    if (text !== '') runs.push({ text, emphasis: strong ? 'strong' : 'plain' });
  };
  for (let mark = line.indexOf(strongMark); mark !== -1; mark = line.indexOf(strongMark, mark + strongMark.length)) {
    if (!touchesText(line[strong ? mark - 1 : mark + strongMark.length])) continue;
    push(line.slice(from, mark));
    strong = !strong;
    from = mark + strongMark.length;
  }
  push(line.slice(from));

  return runs;
}

export const plainRun = (text: string): readonly TextRun[] => [{ text, emphasis: 'plain' }];

/** Vypadají kousky stejně? Parsuje se při každém kousku ze streamu, objekty jsou vždy nové. */
export const sameRuns = (a: readonly TextRun[], b: readonly TextRun[]) =>
  a.length === b.length && a.every((run, index) => run.text === b[index]?.text && run.emphasis === b[index]?.emphasis);

/** Řádek věty Báry bez značek: případná značka seznamu a text podle váhy. */
export type SentenceLine = { readonly mark: LineMark | null; readonly runs: readonly TextRun[] };

/** Prázdné řádky na okrajích; na konci nesmí zmizet mezera za rozepsanou odrážkou („- “). */
const blankEdges = /^\s*\n|\n\s*$/g;

function lineOf(line: string): SentenceLine {
  for (const kind of lineKinds) {
    const found = kind.pattern.exec(line);
    if (found) {
      const content = found[2] ?? '';

      // Odrážka bez textu je rozepsaná: puntík přijde až se svým prvním slovem.
      return { mark: content === '' ? null : kind.mark(found[1] ?? ''), runs: inlineRuns(content) };
    }
  }

  return { mark: null, runs: inlineRuns(line) };
}

/**
 * Jediný převod Markdownu Báry (tučné a seznamy) na řádky k vykreslení: stejný pro větu, která
 * se objevuje po slovech, hotovou zprávu i čtečku. Neznámá syntaxe zůstane obyčejným textem.
 */
export const sentenceLines = (text: string): readonly SentenceLine[] => text.replace(blankEdges, '').split('\n').map(lineOf);

/** Co přečte čtečka: text bez značek, ve stejném pořadí jako oko. */
export const heardSentence = (text: string): string =>
  sentenceLines(text)
    .map(({ mark, runs }) => `${mark?.heardPrefix ?? ''}${runs.map((run) => run.text).join('')}`)
    .join('\n')
    .trim();
