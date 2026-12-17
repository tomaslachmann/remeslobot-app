import { createContext, type ComponentType } from 'react';

/** Doklad, který vyřízení karty vystavilo (#1508): firma a ID vystaveného dokladu. */
export type IssuedDocument = { readonly companyId: string; readonly documentId: string };

/**
 * Jak se pod stopou karty otevře PDF dokladu, který vyřízení vystavilo (#1508). Dodá ho obrazovka rozhovoru
 * (`OpenDocumentPdf`, stejná funkce jako v Šuplíku Doklady); karta sama služby nezná. Bez poskytovatele karta PDF nenabídne.
 */
export const IssuedDocumentPdf = createContext<ComponentType<IssuedDocument> | null>(null);
