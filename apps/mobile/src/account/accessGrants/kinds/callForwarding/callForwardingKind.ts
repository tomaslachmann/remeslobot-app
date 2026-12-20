import { onServer, type AccessKindModule } from '../accessKind';

/** Přesměrování hovorů: patří celé firmě, vypínač se přepne jen na serveru (oprávnění telefonu nepotřebuje). */
export const callForwardingKind: AccessKindModule = {
  name: 'call_forwarding',
  title: 'Přesměrování hovorů',
  sees: 'Hovory, které nestihneš vzít, můžou jít na Báru.',
  hidden: 'Hovory, které bereš sám, neuslyší.',
  without: 'Bez přesměrování ti hovory zvoní jen na tvém telefonu.',
  turnOn: onServer,
  turnOff: onServer,
};
