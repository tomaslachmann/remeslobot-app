import type { Failure } from './decide.ts';

// Komentář má strop 65 536 znaků; výpis se zkrátí dřív a řekne, kolik testů vynechal.
const MAX_TESTS = 30;
const MAX_MESSAGE = 1500;

export function fenced(text: string): string {
  const longest = Math.max(0, ...[...text.matchAll(/`+/g)].map((match) => match[0].length));
  const fence = '`'.repeat(Math.max(3, longest + 1));
  return `${fence}text\n${text}\n${fence}`;
}

function shortened(message: string): string {
  return message.length > MAX_MESSAGE ? `${message.slice(0, MAX_MESSAGE)}\n… (zkráceno)` : message;
}

// Spadlé testy a špatné aserce z JUnit.
export function failureList(failures: Failure[]): string {
  const shown = failures.slice(0, MAX_TESTS).map((failure) => `**${failure.test}**\n\`${failure.file}\`\n${fenced(shortened(failure.message))}`);
  const hidden = failures.length - shown.length;
  return [`### Spadlé testy (${failures.length})`, ...shown, ...(hidden > 0 ? [`… a dalších ${hidden} v logu běhu.`] : [])].join('\n\n');
}

export function revertedComment(reapplyUrl: string, runUrl: string, failures: Failure[]): string {
  return [
    `Plné CI na \`main\` po sloučení tohoto PR spadlo i po opakování, proto je automaticky vrácené. Sloučené PR na GitHubu nejde znovu otevřít, změny jsou v novém PR: ${reapplyUrl}`,
    `Běh: ${runUrl}`,
    failureList(failures),
  ].join('\n\n');
}

export function reapplyBody(original: number, runUrl: string, failures: Failure[]): string {
  return [
    `Stejné změny jako #${original}, které automatika vrátila z \`main\`, protože plné CI spadlo. Po opravě testů se může sloučit.`,
    `Běh: ${runUrl}`,
    failureList(failures),
  ].join('\n\n');
}

export function notRevertedComment(reason: string, runUrl: string, failures: Failure[]): string {
  return [
    `Plné CI na \`main\` po sloučení tohoto PR spadlo, ale automatika ho nevrátila: ${reason}. Je potřeba se na to podívat ručně.`,
    `Běh: ${runUrl}`,
    failureList(failures),
  ].join('\n\n');
}
