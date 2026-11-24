// Hlavička dokumentu: titul s podtitulem vlevo, číslo s popiskem vpravo (design sekce 19).
// Texty dává volající; dlouhý titul se zalomí ve svém sloupci.
#import "theme.typ": *

#let document-head(title: none, subtitle: none, number-label: none, number: none) = grid(
  columns: (1fr, auto),
  column-gutter: gutter,
  {
    text(font: display-font, weight: 800, size: 30pt, tracking: -0.02em, title)
    if subtitle != none {
      v(4pt, weak: true)
      text(size: 11pt, fill: muted, subtitle)
    }
  },
  if number != none {
    align(right, {
      caption(number-label)
      v(6pt, weak: true)
      text(font: display-font, weight: 800, size: 20pt, number)
    })
  },
)
