---
id: 128173cd-78e6-4a45-bf9a-000000000014
blueprint: verslag
template: demo-inspectieverslag
title: Meetwaarden per inspectiepunt
report_body:
  - type: table
    content:
      - type: tableRow
        content:
          - type: tableHeader
            attrs: { colspan: 2, rowspan: 1 }
            content:
              - type: paragraph
                content: [{ type: text, text: Inspectie van de hoofdleiding }]
      - type: tableRow
        content:
          - type: tableCell
            content:
              - type: paragraph
                content: [{ type: text, text: Waterstand bij de inlaat }]
          - type: tableCell
            content:
              - type: paragraph
                content: [{ type: text, text: Nog te meten, marks: [{ type: italic }] }]
---
