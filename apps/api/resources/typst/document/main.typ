// Vystavený doklad jako PDF/A-3b (#1450, design sekce 19). Data skládá `Documents/Printing/DocumentPdf`:
// tisk z `PrintedDocument` (všechno už text pro člověka), `qr` (SVG QR Platby, nebo `none`) a `isdoc`
// (jméno přiložené ISDOC). Obecné části jsou v `parts/`, části dokladu v `billing/`.
#import "parts/theme.typ": *
#import "parts/page.typ": document-page
#import "parts/head.typ": document-head
#import "parts/parties.typ": parties, party
#import "parts/printable.typ": data
#import "parts/items.typ": items-table
#import "billing/correction.typ": correction
#import "billing/facts.typ": facts
#import "billing/summary.typ": summary

// Plátce má rekapitulaci (#1449) a v položkách cenu bez DPH, sazbu a základ (§ 29 ZDPH);
// neplátce jen cenu a částku.
#let columns = if data.recap.len() > 0 {
  (
    (title: "Položka", width: 1fr, align: left, key: "name"),
    (title: "Množ.", width: 46pt, align: right, key: "quantity"),
    (title: "J.", width: 44pt, align: left, key: "unit"),
    (title: "Cena bez DPH", width: 86pt, align: right, key: "unit_price_net"),
    (title: "Sazba", width: 40pt, align: right, key: "vat_rate"),
    (title: "Základ", width: 82pt, align: right, key: "base", strong: true),
  )
} else {
  (
    (title: "Položka", width: 1fr, align: left, key: "name"),
    (title: "Množ.", width: 50pt, align: right, key: "quantity"),
    (title: "J.", width: 44pt, align: left, key: "unit"),
    (title: "Cena/j.", width: 76pt, align: right, key: "unit_price"),
    (title: "Celkem", width: 82pt, align: right, key: "amount", strong: true),
  )
}

#show: document-page.with(
  title: data.title + " " + data.number,
  author: data.supplier.name,
  running: [#data.title · #data.number],
)

#document-head(title: data.title, subtitle: data.subtitle, number-label: "číslo", number: data.number)
#v(28pt)
#parties(
  party("Dodavatel", data.supplier, notes: (data.supplier.vat_status, data.supplier.registry)),
  party("Odběratel", data.buyer),
)
#v(gutter)
#facts(data)
#correction(data)
#v(gutter)
#items-table(columns, data.lines, tail: summary(data))

#pdf.attach(
  "attachments/" + data.isdoc,
  relationship: "alternative",
  mime-type: "application/xml",
  description: "Doklad ve formátu ISDOC " + data.number,
)
