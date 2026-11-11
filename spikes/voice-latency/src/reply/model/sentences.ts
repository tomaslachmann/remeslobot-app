// Dělí streamovaný text na věty podle interpunkce (strukturní znaky, ne porozumění jazyku),
// aby šla první věta do syntézy hned, jak ji model dopíše.
const END = /[.!?…]["“”»)]*\s/u;

export class SentenceChunker {
  #buffer = '';

  push(text: string): string[] {
    this.#buffer += text;
    const done: string[] = [];
    let match = END.exec(this.#buffer);
    while (match !== null) {
      const end = match.index + match[0].length;
      const sentence = this.#buffer.slice(0, end).trim();
      if (sentence !== '') done.push(sentence);
      this.#buffer = this.#buffer.slice(end);
      match = END.exec(this.#buffer);
    }
    return done;
  }

  flush(): string | null {
    const rest = this.#buffer.trim();
    this.#buffer = '';
    return rest === '' ? null : rest;
  }
}
