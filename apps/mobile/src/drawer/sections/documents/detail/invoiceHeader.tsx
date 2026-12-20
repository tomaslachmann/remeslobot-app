import type { ReactNode } from 'react';
import { StyleSheet, View } from 'react-native';
import { amountOf } from '@/text/figures';
import { renderTrailing } from '@/ui/drawer/listRow/trailing/trailingKinds';
import { drawerTexts } from '../../../drawerTexts';
import { documentDateWords } from '../documentDate';
import { billingTrailing } from '../record/invoiceRecordKind';
import type { Invoice } from './useInvoice';

const texts = drawerTexts.documents.detail;

/** Nadpis faktury: „Faktura 2026000042“; dokud se nenačetla, obecné „Doklad“. */
export const invoiceTitle = (invoice: Invoice | null): string => (invoice === null ? texts.fallbackTitle : texts.invoice(invoice.number));

/** Věta pod nadpisem: odběratel, částka k úhradě, zbytek nebo přeplatek a splatnost; co faktura nemá, v ní není. */
export function invoiceLead(invoice: Invoice, year: number): string | undefined {
  const { buyer, payable_hellers, outstanding_hellers, currency, due_date, billing_state } = invoice;
  const open = billing_state === 'payable' || billing_state === 'overdue';
  const balance = outstanding_hellers < 0 ? texts.overpaid(amountOf(-outstanding_hellers, currency)) : open && outstanding_hellers !== payable_hellers ? texts.remaining(amountOf(outstanding_hellers, currency)) : null;
  const parts = [buyer, amountOf(payable_hellers, currency), balance, due_date === null ? null : documentDateWords({ kind: 'due', day: due_date }, year)].filter((part) => part !== null);

  return parts.length === 0 ? undefined : parts.join(' · ');
}

/** Stav úhrady slovem nad nadpisem (stejné slovo jako vpravo v řádku přihrádky); stav, který aplikace nezná, nic. */
export function InvoiceStatus({ invoice }: { invoice: Invoice }): ReactNode {
  const trailing = billingTrailing(invoice.billing_state);

  return trailing === undefined ? null : <View style={styles.status}>{renderTrailing(trailing)}</View>;
}

const styles = StyleSheet.create({ status: { flexDirection: 'row', alignItems: 'center' } });
