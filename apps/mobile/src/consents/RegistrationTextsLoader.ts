import type { RegistrationTexts, RegistrationTextsSource } from './RegistrationTexts';

/**
 * Stav textů obrazovky registrace. `loading` drží předchozí texty (nové znění po
 * `consents_outdated`): obrazovka je ukáže, ale políčka i tlačítko vypne, dokud nepřijdou nové.
 */
export type TextsState =
  | { status: 'loading'; texts: RegistrationTexts | null }
  | { status: 'ready'; texts: RegistrationTexts }
  | { status: 'failed' };

/** Načítá texty registrace a znovu je načte na požádání (nové znění, „Zkusit znovu“). */
export class RegistrationTextsLoader {
  private current: TextsState = { status: 'loading', texts: null };
  private attempt = 0;
  private readonly listeners = new Set<() => void>();

  constructor(private readonly source: RegistrationTextsSource) {}

  readonly state = (): TextsState => this.current;

  readonly subscribe = (listener: () => void): (() => void) => {
    this.listeners.add(listener);

    return () => this.listeners.delete(listener);
  };

  /** Načte texty; výsledek staršího pokusu, který doběhne později, se zahodí. */
  readonly load = async (): Promise<void> => {
    const attempt = ++this.attempt;
    this.set({ status: 'loading', texts: this.current.status === 'failed' ? null : this.current.texts });
    try {
      const texts = await this.source.load();
      if (attempt === this.attempt) this.set({ status: 'ready', texts });
    } catch {
      if (attempt === this.attempt) this.set({ status: 'failed' });
    }
  };

  private set(state: TextsState): void {
    this.current = state;
    this.listeners.forEach((listener) => listener());
  }
}
