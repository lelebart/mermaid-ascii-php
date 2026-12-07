<?php
require __DIR__ . '/../MermaidAscii.php';
$cases = array(
'classico TD' => "graph TD
    A[Natale] -->|Prendi soldi| B(Vai a fare spese)
    B --> C{Ci penso}
    C -->|Uno| D[Laptop]
    C -->|Due| E[iPhone]
    C -->|Tre| F[fa:fa-car Auto]",
'one-liner LR' => "graph LR; A-->B; B-->C",
'ciclo LR' => "flowchart LR
    P[Preventivo] --> Q{Accettato?}
    Q -- sì --> G[Grafica]
    Q -- no --> P
    G --> PR[Produzione] --> PO([Posa])",
'archi lunghi + stili' => "graph TD
    A --> B --> C --> D
    A ==> D
    B -.-> D
    A & B --- E",
'BT' => "graph BT\n A[Base] --> B[Cima]\n A --> C[Altro]",
'RL' => "graph RL\n A[Destra] -->|via| B[Sinistra]",
'non flowchart' => "sequenceDiagram\n A->>B: ciao",
);
$r = new MermaidAscii();
foreach ($cases as $name => $src) {
    echo "===== $name =====\n";
    $t = $r->render($src);
    echo $t === null ? "(null: non supportato)\n" : $t . "\n";
}
echo "===== ASCII =====\n";
$a = new MermaidAscii(array('ascii' => true));
echo $a->render($cases['ciclo LR']), "\n";
