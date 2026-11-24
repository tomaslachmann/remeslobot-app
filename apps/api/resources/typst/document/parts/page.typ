// Stránka dokumentu: A4, okraje podle designu, zápatí jen s číslem strany „Strana X z Y“ (rozhodnutí
// zakladatele k #272: žádné kontakty, logo ani podpis). Od druhé strany je v záhlaví `running`, např.
// titul a číslo dokumentu, aby šlo volné listy přiřadit.
#import "theme.typ": *

#let document-page(title: none, author: none, running: none, body) = {
  set document(title: title, author: author)
  set page(
    paper: "a4",
    margin: (x: 50pt, top: 56pt, bottom: 64pt),
    header: context if counter(page).get().first() > 1 and running != none {
      set text(size: 9.5pt, fill: quiet)
      running
    },
    footer: context {
      set text(size: 9.5pt, fill: quiet)
      line(length: 100%, stroke: 0.5pt + border)
      v(2pt)
      align(center)[Strana #counter(page).get().first() z #counter(page).final().first()]
    },
  )
  set text(font: body-font, size: 10.5pt, fill: ink, lang: "cs")
  set par(leading: 0.55em)
  body
}
