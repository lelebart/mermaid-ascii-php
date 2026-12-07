# MermaidAscii

Mermaid diagrams (flowchart/graph) rendered as "terminal-style" text, in pure PHP.
No JS, no SVG. PHP 5.6 → 8.x, zero dependencies.

## Files
- `MermaidAscii.php` — the engine: `render($mmd)` → text, `toHtml($mmd)` → `<pre>`
- `MermaidAsciiMarkdown.php` — hook for any Markdown→HTML converter (filter or decorator)
- `mermaid-ascii.css` — terminal styling (line-height 1, so lines connect seamlessly)
- `esempio.php` — demo/test page

## Usage with your class (whichever it is)
```php
require 'MermaidAscii.php';
require 'MermaidAsciiMarkdown.php';

// A) filter on the generated HTML
$mm   = new MermaidAsciiMarkdown();
$html = $mm->filterHtml($yourConverter->text($markdown));   // or ->convert(), etc.

// B) decorator: same interface as before
$conv = new MermaidAsciiDecorator($yourConverter);          // filtered methods: text, parse, convert, transform, toHtml, render…
$html = $conv->text($markdown);
// different method name?  new MermaidAsciiDecorator($c, array('myMethod'))

// C) direct .mmd file
echo (new MermaidAscii())->toHtml(file_get_contents('flow.mmd'));
```
Options: `new MermaidAscii(array('ascii' => true))` for ASCII-only characters,
`'gap' => 6` to space out nodes, `'showSource' => true` to append the source code.

If the block is not a flowchart (sequenceDiagram, gantt…), it is left as-is: no errors thrown.

## Known limitations
- flowchart/graph only; `subgraph`, `classDef`, and `style` are ignored
- character width: 1 column per character (emojis and CJK ideographs will break alignment)
- heavily tangled graphs remain readable, though with `┼` intersections