<?php
/**
 * Aggancio di MermaidAscii a un convertitore Markdown → HTML QUALSIASI.
 *
 * Non tocca il convertitore: lavora sul suo HTML in uscita, cercando i blocchi
 * di codice recintati che quasi tutti i parser producono così:
 *
 *     ```mermaid            →   <pre><code class="language-mermaid">…</code></pre>
 *
 * (Parsedown, ParsedownExtra, league/commonmark, michelf/php-markdown, cebe,
 *  e anche il classico <pre lang="mermaid"> o class="mermaid").
 *
 * Tre modi d'uso, dal più semplice:
 *
 *   1) Filtro sull'HTML      $html = $mm->filterHtml($parser->text($md));
 *   2) Decoratore            $parser = new MermaidAsciiDecorator($parser);
 *                            $html = $parser->text($md);   // stessi metodi di prima
 *   3) Prima del parser      $md = $mm->filterMarkdown($md); // solo se il parser
 *                                                            // lascia passare l'HTML
 *
 * Bonus "testo grezzo": i blocchi ```terminal / ```console / ```text / ```ascii
 * restano testo ma ricevono la classe "md-terminal" per lo stile da terminale.
 *
 * PHP 5.6 → 8.x.
 */
class MermaidAsciiMarkdown
{
    private $renderer;
    private $terminalClass;

    public function __construct(MermaidAscii $renderer = null, $terminalClass = 'md-terminal')
    {
        $this->renderer = $renderer ? $renderer : new MermaidAscii();
        $this->terminalClass = $terminalClass;
    }

    /** Dopo la conversione: sostituisce i blocchi mermaid nell'HTML. */
    public function filterHtml($html)
    {
        $html = (string) $html;
        if (stripos($html, '<pre') === false) {
            return $html;
        }
        $self = $this;
        $out = preg_replace_callback(
            '~<pre\b([^>]*)>\s*<code\b([^>]*)>(.*?)</code>\s*</pre>~is',
            function ($m) use ($self) {
                return $self->replaceBlock($m[0], $m[1] . ' ' . $m[2], $m[3]);
            },
            $html
        );
        return $out === null ? $html : $out;
    }

    /** Prima della conversione: blocchi ```mermaid → <pre> HTML grezzo. */
    public function filterMarkdown($markdown)
    {
        $renderer = $this->renderer;
        $out = preg_replace_callback(
            '/^([ \t]{0,3})(`{3,}|~{3,})[ \t]*mermaid[^\n]*\n(.*?)\n[ \t]{0,3}\2[ \t]*$/ims',
            function ($m) use ($renderer) {
                $html = $renderer->toHtml($m[3]);
                return $html === null ? $m[0] : "\n" . $html . "\n";
            },
            (string) $markdown
        );
        return $out === null ? $markdown : $out;
    }

    /** @internal chiamato dalla closure (pubblico per compatibilità PHP 5.6). */
    public function replaceBlock($whole, $attrs, $code)
    {
        if (preg_match('/(?:^|[\s"\'=-])mermaid(?=$|[\s"\'])/i', $attrs)) {
            $src = html_entity_decode(strip_tags($code), ENT_QUOTES, 'UTF-8');
            $html = $this->renderer->toHtml($src);
            return $html === null ? $whole : $html;
        }
        if ($this->terminalClass !== ''
            && preg_match('/(?:^|[\s"\'=-])(terminal|console|shell-session|text|txt|ascii)(?=$|[\s"\'])/i', $attrs)) {
            return '<pre class="' . htmlspecialchars($this->terminalClass, ENT_QUOTES, 'UTF-8') . '"><code>'
                 . $code . '</code></pre>';
        }
        return $whole;
    }
}

/**
 * Decoratore: avvolge il TUO convertitore senza cambiarne la classe.
 * Ogni metodo viene inoltrato; se il nome è tra quelli "di conversione"
 * il risultato passa dal filtro. Funziona anche con gli oggetti che
 * restituiscono un oggetto stampabile (es. RenderedContent di CommonMark).
 */
class MermaidAsciiDecorator
{
    private $inner;
    private $methods;
    private $filter;

    public function __construct($converter, $methods = null, MermaidAsciiMarkdown $filter = null)
    {
        $this->inner = $converter;
        $this->methods = $methods !== null
            ? (array) $methods
            : array('text', 'line', 'parse', 'convert', 'convertToHtml', 'transform', 'toHtml', 'render');
        $this->filter = $filter ? $filter : new MermaidAsciiMarkdown();
    }

    public function __call($name, $args)
    {
        $out = call_user_func_array(array($this->inner, $name), $args);
        if (!in_array($name, $this->methods, true)) {
            return $out;
        }
        if (is_string($out)) {
            return $this->filter->filterHtml($out);
        }
        if (is_object($out) && method_exists($out, '__toString')) {
            return $this->filter->filterHtml((string) $out);
        }
        return $out;
    }

    public function __get($name)
    {
        return $this->inner->$name;
    }

    public function __set($name, $value)
    {
        $this->inner->$name = $value;
    }

    /** Il convertitore originale, se serve. */
    public function inner()
    {
        return $this->inner;
    }
}
