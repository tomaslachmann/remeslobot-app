// Přepis hovoru z obou stran pro backend. Skládá fragmenty (GPT-Live posílá delty) i celé promluvy
// (Realtime) do řádků „Volající: …“ / „Bára: …“; navazující fragmenty téže strany spojí.
export type Speaker = 'caller' | 'bara';

type Line = { speaker: Speaker; text: string };

const NAMES: Record<Speaker, string> = { caller: 'Volající', bara: 'Bára' };

export class Transcript {
  readonly #lines: Line[] = [];

  /** Fragment přesně tak, jak přišel (delty si nesou vlastní mezery). */
  append(speaker: Speaker, fragment: string): void {
    const last = this.#lines.at(-1);
    if (last?.speaker === speaker) last.text += fragment;
    else this.#lines.push({ speaker, text: fragment });
  }

  /** Celá promluva: od předchozí oddělí mezerou. */
  addTurn(speaker: Speaker, text: string): void {
    const last = this.#lines.at(-1);
    if (last?.speaker === speaker) last.text = `${last.text.trimEnd()} ${text.trim()}`;
    else this.#lines.push({ speaker, text: text.trim() });
  }

  render(): string {
    return this.#lines
      .filter((line) => line.text.trim() !== '')
      .map((line) => `${NAMES[line.speaker]}: ${line.text.trim()}`)
      .join('\n');
  }
}
