import type { ApiClient, paths } from '@remeslobot/contracts';
import type { ConsentField, ConsentName, DocumentView, ReadableDocument, RegistrationTexts, RegistrationTextsSource } from './RegistrationTexts';

type LegalDocuments = paths['/legal-documents']['get']['responses'][200]['content']['application/json'];

/** Texty registrace nejde načíst, nebo k sobě nesedí (souhlas bez políčka či políčko bez znění). */
export class RegistrationTextsUnavailable extends Error {}

/** Texty obrazovky registrace z `GET /legal-documents` (#179). Výpadek sítě vyhodí výjimku. */
export function apiRegistrationTexts(api: ApiClient): RegistrationTextsSource {
  return {
    load: async () => {
      const { data } = await api.GET('/legal-documents');
      if (data === undefined) throw new RegistrationTextsUnavailable('Server texty registrace nevydal.');

      return registrationTextsOf(data);
    },
  };
}

/**
 * Sekce obrazovky z `registration_texts.sections`; každé políčko dostane verzi a otisk znění
 * svého souhlasu z téže odpovědi. Každý povinný souhlas musí mít právě jedno políčko.
 * Dokumenty k přečtení (`documents`) přebírá i s textem odkazu (`title`) beze změny.
 */
export function registrationTextsOf(documents: LegalDocuments): RegistrationTexts {
  const { sections, version, hash } = documents.registration_texts;
  const consents = sections.consents.map(({ name, label }): ConsentField => {
    const document = documents.consents.find((consent) => consent.name === name);
    if (document === undefined) throw new RegistrationTextsUnavailable(`Políčko ${name} nemá znění souhlasu.`);

    // Jména souhlasů určuje server: dokument je vydal jako povinný souhlas, registrace ho přijme.
    // TODO(#336): až kontrakt popíše jména souhlasů v GET /legal-documents jako výčet, přetypování odpadne.
    return { name: name as ConsentName, label, version: document.version, hash: document.hash };
  });
  const missing = documents.consents.filter((consent) => !consents.some((field) => field.name === consent.name));
  if (missing.length > 0) throw new RegistrationTextsUnavailable(`Souhlas ${missing[0]?.name} nemá políčko.`);
  const readable = documents.documents.map(
    // Jména dokumentů k přečtení určuje server stejně jako jména souhlasů.
    // TODO(#336): až kontrakt popíše jména v GET /legal-documents jako výčet, přetypování odpadne.
    ({ name, title, version, hash, content }): ReadableDocument => ({ name: name as DocumentView['name'], title, version, hash, content }),
  );

  return {
    title: sections.title,
    explanation: sections.explanation,
    consents,
    note: sections.note,
    submit: sections.submit,
    version: { version, hash },
    documents: readable,
  };
}
