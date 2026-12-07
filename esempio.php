<?php
/* Esempio minimo: php esempio.php > esempio.html  (oppure aprilo dal server) */
require __DIR__ . '/MermaidAscii.php';
require __DIR__ . '/MermaidAsciiMarkdown.php';

$md = <<<'MD'
## Flusso di una commessa

```mermaid
flowchart TD
  C[Cliente] --> S[Sopralluogo] --> P[Preventivo]
  P --> A{Accettato?}
  A -- no --> P
  A -- sì --> G["Grafica<br>bozzetti"]
  G --> PR[Pratica comune]
  G --> PD[[Produzione]]
  PR -.-> PD
  PD ==> PO([Posa in opera])
```

```mermaid
graph LR; Bozza -->|ok| Stampa --> Laminazione --> Taglio --> Posa
```

```terminal
$ php -v
PHP 5.6.40 (fpm-fcgi) (built: Jan 10 2019)
```
MD;

// Qui ci va il TUO convertitore. Per l'esempio ne basta uno finto
// che trasforma solo i blocchi recintati, come fanno tutti i parser.
function convertitoreFinto($md) {
    return preg_replace_callback('/```(\w*)\n(.*?)\n```/s', function ($m) {
        return '<pre><code class="language-' . $m[1] . '">' . htmlspecialchars($m[2]) . '</code></pre>';
    }, preg_replace('/^## (.*)$/m', '<h2>$1</h2>', $md));
}

$filtro = new MermaidAsciiMarkdown();
$html = $filtro->filterHtml(convertitoreFinto($md));
?><!doctype html>
<html lang="it"><meta charset="utf-8"><title>MermaidAscii</title>
<link rel="stylesheet" href="mermaid-ascii.css">
<body style="font-family:sans-serif;max-width:60em;margin:2em auto;padding:0 1em">
<?= $html ?>
</body></html>
