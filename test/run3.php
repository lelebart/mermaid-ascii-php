<?php
require __DIR__.'/../MermaidAscii.php';
$r=new MermaidAscii();
$c=array(
"sequenza"=>"sequenceDiagram
participant C as Cliente
participant G as Grafica
C->>G: Richiesta bozzetto
G-->>C: Bozzetto
C->>C: Valuta
Note over C,G: Accordo raggiunto
loop ogni giorno
G->>C: Aggiornamento
end
alt approvato
C-xG: Ok
else rifiutato
C-->>G: No
end",
"stato"=>"stateDiagram-v2
  [*] --> Preventivo
  Preventivo --> Grafica: accettato
  Grafica --> Produzione
  Produzione --> Posa: finito
  Posa --> [*]",
"stato LR"=>"stateDiagram-v2\n direction LR\n [*] --> A\n A --> B: vai\n B --> [*]",
);
foreach($c as $n=>$s){echo "=== $n ===\n",$r->render($s),"\n";}
echo "=== ascii seq ===\n",(new MermaidAscii(array('ascii'=>true)))->render($c['sequenza']),"\n";
$w=new MermaidAscii(array('maxWidth'=>60));
$g="graph LR\n A[Alfa uno]-->B[Beta due]-->C[Gamma tre]-->D[Delta quattro]-->E[Epsilon cinque]";
echo "=== maxWidth 60 ===\n",$w->render($g),"\n";
echo (new MermaidAscii())->toHtml($c['sequenza'])===null?"html null\n":"html ok\n";
