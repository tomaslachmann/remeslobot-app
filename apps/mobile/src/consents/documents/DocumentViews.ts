import type { DocumentView } from '@/consents/RegistrationTexts';

/**
 * Dokumenty k přečtení, které uživatel na obrazovce registrace otevřel (#178), ve znění, které
 * viděl. Registrace je pošle serveru, který zobrazení zapíše u uživatele (ne mezi souhlasy).
 * Žije jen v paměti po dobu registrace; nic se neodkládá na později (ADR 0043).
 */
export class DocumentViews {
  private readonly viewed = new Map<DocumentView['name'], DocumentView>();

  /** Zapamatuje si ukázané znění; další otevření téhož dokumentu platí to poslední. */
  record({ name, version, hash }: DocumentView): void {
    this.viewed.set(name, { name, version, hash });
  }

  all(): DocumentView[] {
    return [...this.viewed.values()];
  }
}
