import type { IconName } from '@/ui/icon/icons';

/**
 * E-mail píše zákazník a server ověří jen jeho tvar, ten ale pustí i `?bcc=…` před zavináčem. Zakódovaná
 * část před posledním `@` nemůže do konceptu přidat příjemce, předmět ani přílohu.
 */
function mailtoHref(value: string): string {
  const at = value.lastIndexOf('@');

  return `mailto:${encodeURIComponent(value.slice(0, at))}${value.slice(at)}`;
}

const withoutSpaces = (value: string) => value.replaceAll(' ', '');

export type ContactRoute = {
  /** Odkaz, který otevře volání nebo poštu. */
  readonly href: (value: string) => string;
  readonly icon: IconName;
  /** Druhá cesta na stejný kontakt (SMS k číslu); pošta ji nemá. */
  readonly alternative?: { readonly href: (value: string) => string };
};

/** Jak se ozvat na kontakt podle druhu; druh, který aplikace nezná, cestu nemá. */
const contactRoutes: Readonly<Record<string, ContactRoute>> = {
  phone: { href: (value) => `tel:${withoutSpaces(value)}`, icon: 'phone', alternative: { href: (value) => `sms:${withoutSpaces(value)}` } },
  email: { href: mailtoHref, icon: 'email' },
};

/** Cesta, jak se ozvat na kontakt druhu `type`; `undefined`, když tenhle druh aplikace nezná. */
export const contactRouteOf = (type: string): ContactRoute | undefined => (Object.hasOwn(contactRoutes, type) ? contactRoutes[type] : undefined);
