import { expect, it } from 'vitest';
import { heardSentence, sentenceLines } from './sentenceMarkup';

const strong = (text: string) => ({ text, emphasis: 'strong' });
const plain = (text: string) => ({ text, emphasis: 'plain' });
const runsOf = (text: string) => sentenceLines(text).map((line) => line.runs);
const marksOf = (text: string) => sentenceLines(text).map((line) => line.mark?.shown ?? null);

it.each([
  ['tučné uprostřed věty', 'Máš **dvě** obhlídky', [plain('Máš '), strong('dvě'), plain(' obhlídky')]],
  ['tučné na začátku i konci', '**Dnes** a **zítra**', [strong('Dnes'), plain(' a '), strong('zítra')]],
  ['uvnitř slova', 'pod**lahy**', [plain('pod'), strong('lahy')]],
  ['bez značek beze změny', 'Dnes máš volno', [plain('Dnes máš volno')]],
])('převede %s', (_case, text, runs) => {
  expect(runsOf(text)).toEqual([runs]);
});

it('tučné, které se ještě neuzavřelo, platí do konce řádku a hvězdičky nejsou vidět', () => {
  expect(runsOf('Máš **Pátek 6.')).toEqual([[plain('Máš '), strong('Pátek 6.')]]);
});

it('neuzavřené tučné nepřeteče na další řádek', () => {
  expect(runsOf('**Pátek\nSobota')).toEqual([[strong('Pátek')], [plain('Sobota')]]);
});

it.each([
  ['hvězdičky mezi mezerami', '2 ** 3'],
  ['násobení bez mezer', '2**3 = 8'],
  ['tři hvězdičky', '***text***'],
  ['čtyři hvězdičky', '****'],
  ['kurzíva', '*kurzíva* a _taky_'],
  ['kód', '`kód`'],
  ['nadpis', '# Nadpis'],
  ['odkaz', '[text](https://example.com)'],
  ['oddělovač', '---'],
])('neznámá syntaxe (%s) zůstane obyčejným textem', (_case, text) => {
  expect(sentenceLines(text)).toEqual([{ mark: null, runs: [plain(text)] }]);
});

it.each([
  ['pomlčka', '- Pátek', '•', 'Pátek', 'Pátek'],
  ['hvězdička', '* Pátek', '•', 'Pátek', 'Pátek'],
  ['odsazená odrážka', '  - Pátek', '•', 'Pátek', 'Pátek'],
  ['číslo', '1. Pátek', '1.', 'Pátek', '1. Pátek'],
  ['dvojmístné číslo', '12. Pátek', '12.', 'Pátek', '12. Pátek'],
  ['datum', '6. 11. obhlídka', '6.', '11. obhlídka', '6. 11. obhlídka'],
  ['minus před částkou', '- 500 Kč', '-', '500 Kč', '- 500 Kč'],
  ['pomlčka před časem', '- 10:00 obhlídka', '-', '10:00 obhlídka', '- 10:00 obhlídka'],
  ['hvězdička před číslem', '* 500 Kč', '•', '500 Kč', '500 Kč'],
])('seznam: %s', (_case, text, mark, content, heard) => {
  expect(sentenceLines(text)).toEqual([{ mark: expect.objectContaining({ shown: mark }), runs: [plain(content)] }]);
  expect(heardSentence(text)).toBe(heard);
});

it.each([
  ['pomlčka bez mezery', '-Pátek'],
  ['plus (příplatek)', '+ 300 Kč za dopravu'],
  ['čas', '13:00 obhlídka'],
  ['číslo bez tečky', '3 obhlídky'],
])('%s seznam není', (_case, text) => {
  expect(marksOf(text)).toEqual([null]);
  expect(heardSentence(text)).toBe(text);
});

it('tučné v odrážce a čtečka bez značek ve stejném pořadí jako oko', () => {
  const text = 'Zítra:\n\n- **Pátek 6. 11., 10:00–11:00**: obhlídka u Jany\n* Sobota\n1. **Metr**';

  expect(marksOf(text)).toEqual([null, null, '•', '•', '1.']);
  expect(runsOf(text)[2]).toEqual([strong('Pátek 6. 11., 10:00–11:00'), plain(': obhlídka u Jany')]);
  expect(heardSentence(text)).toBe('Zítra:\n\nPátek 6. 11., 10:00–11:00: obhlídka u Jany\nSobota\n1. Metr');
});

it('zavírací značka bez otevřeného tučného zmizí a váhu nepřepne', () => {
  expect(heardSentence('**Pátek\n10:00** obhlídka')).toBe('Pátek\n10:00 obhlídka');
  expect(runsOf('10:00** obhlídka')[0]?.every((run) => run.emphasis === 'plain')).toBe(true);
});

it.each([
  ['po zbylé značce', 'Máš **', 'Máš'],
  ['po polovině otevírací značky', 'Máš *', 'Máš'],
  ['po polovině zavírací značky', 'Máš **Pátek*', 'Máš Pátek'],
  ['po polovině zavírací značky v odrážce', '- **Pátek*', 'Pátek'],
])('odpověď useknutá %s hvězdičky neukáže', (_case, text, heard) => {
  expect(heardSentence(text)).toBe(heard);
});

it.each([
  ['značka uvnitř textu', 'Máš **\nDalší'],
  ['kurzíva na konci', 'Máš *kurzívu*'],
  ['hvězdička po uzavřeném tučném', '**A** b*'],
  ['neuzavřené tučné uvnitř textu', '**Pátek*\nDalší'],
])('neúplná značka mimo konec textu zůstane: %s', (_case, text) => {
  expect(heardSentence(text)).toContain('*');
});

it('rozepsaná odrážka nemá značku ani text, dokud nepřijde první slovo', () => {
  expect(sentenceLines('- ')).toEqual([{ mark: null, runs: [] }]);
  expect(sentenceLines('Zítra:\n- ')).toEqual([{ mark: null, runs: [plain('Zítra:')] }, { mark: null, runs: [] }]);
});

it('prázdné řádky na okrajích se zahodí, uvnitř zůstanou', () => {
  expect(heardSentence('\n\nDnes\n\nZítra\n\n')).toBe('Dnes\n\nZítra');
});
