# MermaidAscii

Diagrammi Mermaid (flowchart/graph) resi come testo "da terminale", in PHP puro.
Niente JS, niente SVG. PHP 5.6 → 8.x, nessuna dipendenza.

## File
- `MermaidAscii.php` — il motore: `render($mmd)` → testo, `toHtml($mmd)` → `<pre>`
- `MermaidAsciiMarkdown.php` — aggancio a qualsiasi convertitore Markdown→HTML (filtro o decoratore)
- `mermaid-ascii.css` — stile da terminale (interlinea 1, così le linee si toccano)
- `esempio.php` — pagina di prova

## Uso con la tua classe (qualunque sia)
```php
require 'MermaidAscii.php';
require 'MermaidAsciiMarkdown.php';

// A) filtro sull'HTML prodotto
$mm   = new MermaidAsciiMarkdown();
$html = $mm->filterHtml($tuoConvertitore->text($markdown));   // o ->convert(), ecc.

// B) decoratore: stessa interfaccia di prima
$conv = new MermaidAsciiDecorator($tuoConvertitore);          // metodi filtrati: text, parse, convert, transform, toHtml, render…
$html = $conv->text($markdown);
// nome del metodo diverso?  new MermaidAsciiDecorator($c, array('mioMetodo'))

// C) file .mmd diretto
echo (new MermaidAscii())->toHtml(file_get_contents('flusso.mmd'));
```
Opzioni: `new MermaidAscii(array('ascii' => true))` per soli caratteri ASCII,
`'gap' => 6` per distanziare i nodi, `'showSource' => true` per allegare il sorgente.

Se il blocco non è un flowchart (sequenceDiagram, gantt…) resta com'era: nessun errore.

## Limiti noti
- solo flowchart/graph; subgraph, classDef e style vengono ignorati
- larghezza caratteri: 1 colonna per carattere (emoji e ideogrammi CJK sballano l'allineamento)
- grafi molto intrecciati restano leggibili ma con incroci ┼
