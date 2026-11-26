---
id: 128173cd-78e6-4a45-bf9a-000000000013
blueprint: verslag
template: demo-inspectieverslag
title: Werkvolgorde bij een inspectie
report_body:
  - type: orderedList
    attrs: { start: 1 }
    content:
      - type: listItem
        content:
          - type: paragraph
            content: [{ type: text, text: Maak de toegang vrij. }]
      - type: listItem
        content:
          - type: paragraph
            content: [{ type: text, text: Controleer de aansluiting. }]
          - type: bulletList
            content:
              - type: listItem
                content:
                  - type: paragraph
                    content: [{ type: text, text: Noteer de waterstand., marks: [{ type: bold }] }]
---
