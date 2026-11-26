---
id: 128173cd-78e6-4a45-bf9a-000000000011
blueprint: verslag
template: demo-inspectieverslag
title: Inspectieverslag aan huis
report_body:
  - type: heading
    attrs: { level: 2 }
    content:
      - { type: text, text: Bevindingen ter plaatse, marks: [{ type: bold }] }
  - type: paragraph
    content:
      - { type: text, text: Deze toelichting vervalt. }
  - type: paragraph
    content:
      - { type: text, text: 'Advies: ' }
      - { type: text, text: Controleer de aansluiting, marks: [{ type: italic }] }
      - { type: text, text: '.' }
  - type: paragraph
    content:
      - { type: text, text: Lees de inspectiegids, marks: [{ type: link, attrs: { href: '/inspectiegids/inspectie-aan-huis', target: '_blank' } }, { type: italic }] }
---
