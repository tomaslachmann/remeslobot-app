import type { Href } from 'expo-router';
import type { DetailKind, DetailModule, DetailParams, DetailRequest, DetailTargets } from './detailModule';
import { appointmentDetail } from './kinds/appointment/appointmentDetail';
import { windowDetail } from './kinds/window/windowDetail';

/**
 * Registr druhů detailu po klepnutí na kalendář (#606): termín a volné okno. Typ vyžaduje modul pro každý druh,
 * obrazovka, trasa i rozhovor se podle druhu nevětví, jen sáhnou do registru.
 */
export const detailKinds: { readonly [Kind in DetailKind]: DetailModule<DetailTargets[Kind]> } = { appointment: appointmentDetail, window: windowDetail };

/** Druh, který tahle verze aplikace zná (odkaz z jiné verze může nést jiný). */
export const isDetailKind = (kind: string): kind is DetailKind => Object.hasOwn(detailKinds, kind);

/** Parametry trasy pro údaje druhu `kind`. */
function paramsOf<Kind extends DetailKind>(kind: Kind, target: DetailTargets[Kind]): Record<string, string> {
  const module: DetailModule<DetailTargets[Kind]> = detailKinds[kind];

  return module.params(target);
}

/** Cesta detailu firmy `companyId`: druh je část adresy, údaje jsou parametry. */
export function detailHref(companyId: string, { kind, ...target }: DetailRequest): Href {
  return { pathname: '/(app)/companies/[company]/calendar/[kind]', params: { company: companyId, kind, ...paramsOf(kind, target) } };
}

/** Údaje druhu `kind` z parametrů adresy, nebo `null`, když chybí. */
function targetOf<Kind extends DetailKind>(kind: Kind, params: DetailParams): DetailTargets[Kind] | null {
  const module: DetailModule<DetailTargets[Kind]> = detailKinds[kind];

  return module.targetOf(params);
}

/** Co trasa otevírá z druhu a parametrů adresy, nebo `null`, když tahle verze aplikace druh nezná nebo chybí údaje. */
export function requestOf(kind: string, params: DetailParams): DetailRequest | null {
  if (!isDetailKind(kind)) return null;
  const target = targetOf(kind, params);

  // Přetypování je nutné: TypeScript neumí z obecného `Kind` a jeho údajů složit člen sjednocení `DetailRequest`; `targetOf` vrací údaje právě druhu `kind`.
  return target === null ? null : ({ kind, ...target } as DetailRequest);
}
