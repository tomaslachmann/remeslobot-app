// Podepsaný předávací protokol jako PDF/A-3b (#1952). Data skládá `HandoverProtocols/Pdf/HandoverPdf`: zhotovitel
// a zákazník (nebo `none`) jako strany dokladu (`PrintedParty`), zakázka, den podpisu, předaná práce, výhrady (nebo
// `none`), jména příloh fotek v pořadí protokolu, poznámky k fotkám, které PDF vložit neumí, a jméno přílohy
// s podpisem. Společné části tištěných dokumentů jsou v `parts/` (odkazy na
// `document/parts`, renderer je zkopíruje jako soubory).
#import "parts/theme.typ": *
#import "parts/page.typ": document-page
#import "parts/head.typ": document-head
#import "parts/parties.typ": parties, party
#import "parts/printable.typ": data

#show: document-page.with(
  title: data.title + " · " + data.job,
  author: data.company.name,
  running: [#data.title · #as-written(data.job)],
)

#document-head(title: data.title, subtitle: as-written(data.job), number-label: "podepsáno", number: data.signed)
#v(28pt)
#parties(
  party("Zhotovitel", data.company),
  if data.customer != none { party("Zákazník", data.customer) },
)
#v(gutter)

#caption("Předaná práce")
#v(8pt, weak: true)
#as-written(data.work)

#if data.reservations != none {
  v(gutter)
  caption("Výhrady")
  v(8pt, weak: true)
  as-written(data.reservations)
}

#if data.photos.len() > 0 or data.photo_notes.len() > 0 {
  v(gutter)
  caption("Fotky")
  v(8pt, weak: true)
  grid(
    columns: (1fr, 1fr),
    gutter: 10pt,
    ..data.photos.map(photo => image("attachments/" + photo, width: 100%, height: 200pt, fit: "contain")),
  )
  for note in data.photo_notes {
    v(6pt, weak: true)
    text(size: 9.5pt, fill: muted, note)
  }
}

#v(gutter)
#block(breakable: false, {
  caption("Podpis zákazníka")
  v(8pt, weak: true)
  image("attachments/" + data.signature, height: 64pt)
  line(length: 200pt, stroke: 0.5pt + border)
  v(4pt, weak: true)
  text(size: 9.5pt, fill: muted)[Podepsáno #data.signed]
})
