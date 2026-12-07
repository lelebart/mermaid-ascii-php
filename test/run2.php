<?php
require __DIR__ . '/../MermaidAscii.php';
$r = new MermaidAscii();
$cases = array(
'workflow TD con ritorno' => 'flowchart TD
  C[Cliente] --> S[Sopralluogo]
  S --> P[Preventivo]
  P --> A{Accettato?}
  A -- no --> P
  A -- sì --> G["Grafica<br>bozzetti"]
  G --> PR[Pratica comune]
  G --> PD[[Produzione]]
  PR -.-> PD
  PD ==> PO([Posa in opera])
  PO --> F((Fine))',
'forme archi' => 'graph LR
  A <--> B
  B --x C
  C --o D
  D -. forse .-> E
  E == sicuro ==> F
  F ~~~ G',
'auto-anello' => "graph TD\n A[Riprova] -->|errore| A\n A --> B[Ok]",
);
foreach ($cases as $n => $s) { echo "===== $n =====\n", $r->render($s), "\n"; }
echo "\n--- summary: ", $r->summary(), "\n";
