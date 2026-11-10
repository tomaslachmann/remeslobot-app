import type { Href } from 'expo-router';

/** Název parametru adresy detailu, který nese, odkud se detail otevřel. */
export const ORIGIN_PARAM = 'from';

/** Odkud se detail záznamu otevřel, když nezpátky do přihrádky: z výsledku hledání. */
export type RecordOrigin = 'search';

/** Původ z parametru adresy; hodnota, kterou aplikace nezná (odkaz zvenku), původ nemá. */
export const originOf = (value: string | undefined): RecordOrigin | undefined => (value === 'search' ? value : undefined);

/** Adresa `href` s původem navíc; podle druhu záznamu se tu nic nevětví, přibude jen parametr. */
export function withOrigin(href: Href, origin: RecordOrigin): Href {
  if (typeof href === 'string') return `${href}${href.includes('?') ? '&' : '?'}${ORIGIN_PARAM}=${origin}` as Href;

  return { ...href, params: { ...href.params, [ORIGIN_PARAM]: origin } } as Href;
}
