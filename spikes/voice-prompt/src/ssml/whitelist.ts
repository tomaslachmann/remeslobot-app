// Validace SSML fragmentu od modelu (varianta b): projde znaky, značky rozloží jako strukturu XML
// a pustí jen whitelist (say-as telephone s číslicemi, break do 600 ms). Text mezi značkami se nijak
// nečte ani neupravuje (ADR 0041), jen se escapuje. Při jakékoli chybě vrátí čistý text bez značek.
import { escapeXml } from '../azure/synthesize.ts';

export type Checked = { fragment: string; valid: boolean; problems: string[]; tags: number };
type Token = { kind: 'text'; text: string } | { kind: 'tag'; raw: string };

const tokens = (input: string): Token[] => {
  const out: Token[] = [];
  let at = 0;
  while (at < input.length) {
    const open = input.indexOf('<', at);
    if (open === -1) return [...out, { kind: 'text', text: input.slice(at) }];
    if (open > at) out.push({ kind: 'text', text: input.slice(at, open) });
    const close = input.indexOf('>', open);
    if (close === -1) return [...out, { kind: 'text', text: input.slice(open) }];
    out.push({ kind: 'tag', raw: input.slice(open + 1, close) });
    at = close + 1;
  }
  return out;
};

/** `name a="b" c="d"` → jméno a atributy; null, když tvar není čistý XML tag. */
function parseTag(raw: string): { name: string; attrs: Record<string, string>; selfClosing: boolean; closing: boolean } | null {
  const closing = raw.startsWith('/');
  const selfClosing = raw.endsWith('/');
  const body = raw.slice(closing ? 1 : 0, selfClosing ? -1 : undefined).trim();
  const space = body.indexOf(' ');
  const name = space === -1 ? body : body.slice(0, space);
  const attrs: Record<string, string> = {};
  for (const part of (space === -1 ? '' : body.slice(space + 1)).split('" ').filter(Boolean)) {
    const eq = part.indexOf('="');
    if (eq === -1) return null;
    const value = part.slice(eq + 2);
    attrs[part.slice(0, eq).trim()] = value.endsWith('"') ? value.slice(0, -1) : value;
  }
  return { name, attrs, selfClosing, closing };
}

const isDigits = (text: string) => [...text].every((char) => (char >= '0' && char <= '9') || char === ' ');
const breakMs = (value: string | undefined) => (value?.endsWith('ms') ? Number(value.slice(0, -2)) : Number.NaN);

export function checkSsml(input: string): Checked {
  const problems: string[] = [];
  const parts: string[] = [];
  const plain: string[] = [];
  let inSayAs = false;
  let tags = 0;
  for (const token of tokens(input)) {
    if (token.kind === 'text') {
      if (inSayAs && !isDigits(token.text.trim())) problems.push(`say-as obsahuje „${token.text}“`);
      parts.push(escapeXml(token.text));
      plain.push(escapeXml(token.text));
      continue;
    }
    tags++;
    const tag = parseTag(token.raw);
    if (tag === null) problems.push(`neplatný tag <${token.raw}>`);
    else if (tag.name === 'break' && tag.selfClosing && breakMs(tag.attrs.time) > 0 && breakMs(tag.attrs.time) <= 600) parts.push(`<break time="${breakMs(tag.attrs.time)}ms"/>`);
    else if (tag.name === 'say-as' && !tag.closing && !inSayAs && tag.attrs['interpret-as'] === 'telephone') {
      inSayAs = true;
      parts.push('<say-as interpret-as="telephone">');
    } else if (tag.name === 'say-as' && tag.closing && inSayAs) {
      inSayAs = false;
      parts.push('</say-as>');
    } else problems.push(`mimo whitelist <${token.raw}>`);
  }
  if (inSayAs) problems.push('neuzavřený say-as');
  const valid = problems.length === 0;
  return { fragment: valid ? parts.join('') : plain.join(''), valid, problems, tags };
}
