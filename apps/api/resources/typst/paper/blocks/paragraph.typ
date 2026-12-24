// Odstavec (`ParagraphBlock`), tištěný, jak je napsaný.
#import "../parts/theme.typ": *

#let render(slots, images) = layout(region => as-written(slots.text, width: region.width))
