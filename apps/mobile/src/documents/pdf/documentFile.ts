import type { ApiClient } from '@remeslobot/contracts';
import { answer } from '@/api/answer';
import { documentPdfTexts, paperWordTexts, paperWordWaiting } from './documentPdfTexts';

/** Formát souboru, který telefon stáhne a otevře (#1508, Word #2287). Tlačítko, stažení ani prohlížeč se podle něj nevětví. */
export type DocumentFile = {
  extension: string;
  mimeType: string;
  /** Typ souboru pro nabídku sdílení na iOS. */
  uti: string;
  /** Když formát určí až `Content-Type` odpovědi (fotka, #1548): přepíše příponu a typ. */
  byContentType?: Readonly<Record<string, Pick<DocumentFile, 'extension' | 'mimeType' | 'uti'>>>;
  texts: Readonly<Record<keyof typeof documentPdfTexts, string>>;
  /** Vyžádá soubor, který sám nevzniká; zavolá se, když ještě není. Opakovaná žádost na serveru nic nezdvojí. */
  order?: (api: ApiClient, companyId: string, documentId: string) => Promise<unknown>;
  /** Po vyžádání aplikace sama počká nejvýš `timeoutMs` a soubor otevře; `label` mezitím slyší čtečka. */
  wait?: { timeoutMs: number; label: string };
};

export const pdfFile: DocumentFile = { extension: 'pdf', mimeType: 'application/pdf', uti: 'com.adobe.pdf', texts: documentPdfTexts };

/** Word dokumentu: vznikne, až když si o něj řemeslník řekne (rozhodl zakladatel 24. 12.). */
export const paperWordFile: DocumentFile = {
  extension: 'docx',
  mimeType: 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
  uti: 'org.openxmlformats.wordprocessingml.document',
  texts: paperWordTexts,
  wait: { timeoutMs: 20_000, label: paperWordWaiting },
  // Úspěch nemá tělo (204), `answer` ale čeká data.
  order: (api, company, paper) =>
    answer(
      api
        .PUT('/companies/{company}/papers/{paper}/files/{format}', { params: { path: { company, paper, format: 'docx' } } })
        .then(({ error, response }) => (response.ok ? { data: true, response } : { error, response })),
    ),
};
