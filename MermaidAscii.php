<?php
/**
 * MermaidAscii
 * ------------
 * Converte un diagramma Mermaid "flowchart" / "graph" in testo disegnato con
 * i caratteri box-drawing Unicode (oppure ASCII puro), come se fosse stampato
 * a terminale. Niente JavaScript, niente SVG: l'uscita è testo in un <pre>.
 *
 * Compatibile PHP 5.6 → 8.x. Nessuna dipendenza (non serve mbstring).
 *
 * Supportato:
 *   - intestazione:  graph|flowchart  TD|TB|BT|LR|RL
 *   - nodi:          A  A[q]  A(r)  A([s])  A((c))  A{r}  A{{h}}  A[[s]]  A[(db)]  A>a]  A[/p/]
 *   - archi:         -->  ---  -.->  -.-  ==>  ===  <-->  --x  --o  ~~~ (invisibile)
 *   - etichette:     A -->|testo| B    A -- testo --> B    A -. testo .-> B
 *   - catene e gruppi: A --> B --> C,  A & B --> C & D
 *   - più istruzioni su una riga separate da ';', commenti %%, <br> nelle etichette
 *   - cicli (gli archi all'indietro vengono disegnati con la freccia rovesciata)
 * Ignorato (senza errori): subgraph/end, classDef, class, style, linkStyle, click.
 */
class MermaidAscii
{
    const U = 1;
    const D = 2;
    const L = 4;
    const R = 8;

    const S_NORMAL = 1;
    const S_THICK  = 2;
    const S_DOTTED = 4;

    private $opt;
    private $seq;

    // parse
    private $dir;
    private $ids;
    private $V;
    private $E;
    private $loops;
    private $state;
    private $disc;

    // layout
    private $vert;
    private $flip;
    private $layer;
    private $Lyr;
    private $seg;
    private $up;
    private $down;
    private $x;
    private $cs;
    private $ms;
    private $sc;
    private $tc;
    private $track;
    private $T;
    private $Lz;
    private $lpos;
    private $bandStart;
    private $gapStart;
    private $M;

    // disegno
    private $mask;
    private $sty;
    private $ov;

    private static $SHAPES = array(
        array('(((', array(')))'), 'circle'),
        array('((', array('))'), 'circle'),
        array('([', array('])'), 'stadium'),
        array('[[', array(']]'), 'sub'),
        array('[(', array(')]'), 'round'),
        array('{{', array('}}'), 'diamond'),
        array('[/', array('/]', '\\]'), 'square'),
        array('[\\', array('\\]', '/]'), 'square'),
        array('[', array(']'), 'square'),
        array('(', array(')'), 'round'),
        array('{', array('}'), 'diamond'),
        array('>', array(']'), 'square'),
    );

    public function __construct($options = array())
    {
        $this->opt = array_merge(array(
            'ascii'      => false,          // true = solo caratteri ASCII 7 bit
            'gap'        => null,           // distanza tra nodi dello stesso livello (null = auto)
            'class'      => 'mermaid-ascii',
            'maxWidth'   => null,           // colonne massime: se superate si riprova con spaziatura minima
            'showSource' => false,          // aggiunge <details> con il sorgente Mermaid
        ), (array) $options);
    }

    /* ===================================================================
     * API pubblica
     * =================================================================== */

    /** Testo puro, oppure null se il sorgente non è un flowchart supportato. */
    public function render($source)
    {
        $source = (string) $source;
        $this->seq = null;
        $kind = $this->kind($source);
        if ($kind === 'sequence') {
            if (!class_exists('MermaidAsciiSequence')) {
                require_once dirname(__FILE__) . '/MermaidAsciiSequence.php';
            }
            $this->seq = new MermaidAsciiSequence($this->opt['ascii']);
            $out = $this->seq->render($source);
            if ($out === null) {
                $this->seq = null;
            }
            return $out;
        }
        if ($kind === 'state') {
            $source = $this->stateToFlow($source);
        }
        $gap = $this->opt['gap'];
        $out = $this->renderFlow($source);
        $max = (int) $this->opt['maxWidth'];
        if ($out !== null && $max > 0 && $this->maxLine($out) > $max && $gap !== 1) {
            $this->opt['gap'] = 1;
            $alt = $this->renderFlow($source);
            $this->opt['gap'] = $gap;
            if ($alt !== null) {
                $out = $alt;
            }
        }
        return $out;
    }

    private function renderFlow($source)
    {
        if (!$this->parse($source) || !$this->V) {
            return null;
        }
        $this->layout();
        return $this->draw();
    }

    private function maxLine($t)
    {
        $m = 0;
        foreach (explode("\n", $t) as $l) {
            $m = max($m, self::w($l));
        }
        return $m;
    }

    private function kind($src)
    {
        $front = false;
        foreach (preg_split('/\r\n|\r|\n/', $src) as $raw) {
            $l = trim($raw);
            if ($l === '---') {
                $front = !$front;
                continue;
            }
            if ($front || $l === '' || strpos($l, '%%') === 0) {
                continue;
            }
            if (preg_match('/^sequenceDiagram\b/i', $l)) {
                return 'sequence';
            }
            if (preg_match('/^stateDiagram(-v2)?\b/i', $l)) {
                return 'state';
            }
            return 'flow';
        }
        return 'flow';
    }

    /** stateDiagram(-v2) → flowchart equivalente ([*] = inizio/fine, "A --> B : testo"). */
    private function stateToFlow($src)
    {
        $a = $this->opt['ascii'];
        $dir = 'TD';
        $out = array();
        $n = 0;
        $names = array();
        foreach (preg_split('/\r\n|\r|\n/', $src) as $raw) {
            $l = trim($raw);
            if ($l === '' || strpos($l, '%%') === 0 || $l === '---' || preg_match('/^stateDiagram/i', $l)) {
                continue;
            }
            if (preg_match('/^direction\s+(LR|RL|TB|TD|BT)/i', $l, $m)) {
                $dir = strtoupper($m[1]);
                continue;
            }
            if (preg_match('/^state\s+"([^"]*)"\s+as\s+(\w+)/i', $l, $m)) {
                $names[$m[2]] = $m[1];
                continue;
            }
            if (preg_match('/^(\[\*\]|[\p{L}\p{N}_]+)\s*-->\s*(\[\*\]|[\p{L}\p{N}_]+)\s*(?::\s*(.*))?$/u', $l, $m)) {
                $from = $m[1] === '[*]' ? 'S__start((' . ($a ? '*' : '●') . '))' : $this->stateNode($m[1], $names);
                $to = $m[2] === '[*]' ? 'S__end((' . ($a ? 'o' : '◉') . '))' : $this->stateNode($m[2], $names);
                $lab = isset($m[3]) && trim($m[3]) !== '' ? '|' . trim($m[3]) . '|' : '';
                $out[] = $from . ' -->' . $lab . ' ' . $to;
            }
        }
        return 'flowchart ' . $dir . "\n" . implode("\n", $out);
    }

    private function stateNode($id, $names)
    {
        return $id . '(' . (isset($names[$id]) ? $names[$id] : $id) . ')';
    }

    /** <pre> pronto da inserire nella pagina, oppure null. */
    public function toHtml($source)
    {
        $txt = $this->render($source);
        if ($txt === null) {
            return null;
        }
        $f = ENT_QUOTES | ENT_SUBSTITUTE;
        $html = '<pre class="' . htmlspecialchars($this->opt['class'], $f, 'UTF-8') . '"'
              . ' role="img" aria-label="' . htmlspecialchars($this->summary(), $f, 'UTF-8') . '">'
              . htmlspecialchars($txt, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8')
              . '</pre>';
        if ($this->opt['showSource']) {
            $html .= "\n<details class=\"" . htmlspecialchars($this->opt['class'], $f, 'UTF-8') . '-src">'
                   . '<summary>Sorgente Mermaid</summary><pre><code>'
                   . htmlspecialchars(trim($source), ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8')
                   . '</code></pre></details>';
        }
        return $html;
    }

    /** Descrizione testuale degli archi (per aria-label / lettori di schermo). */
    public function summary()
    {
        if ($this->seq) {
            return $this->seq->summary();
        }
        $p = array();
        foreach ($this->E as $e) {
            $s = $this->V[$e['from']]['lines'][0] . ' → ' . $this->V[$e['to']]['lines'][0];
            if ($e['label'] !== '') {
                $s .= ' (' . $e['label'] . ')';
            }
            $p[] = $s;
        }
        foreach ($this->loops as $v => $labels) {
            foreach ($labels as $lb) {
                $n = $this->V[$v]['lines'][0];
                $p[] = $n . ' → ' . $n . ($lb !== '' ? ' (' . $lb . ')' : '');
            }
        }
        return 'Diagramma di flusso: ' . ($p ? implode('; ', $p) : 'nessun collegamento');
    }

    /* ===================================================================
     * Parse
     * =================================================================== */

    private function parse($src)
    {
        $this->dir = null;
        $this->ids = array();
        $this->V = array();
        $this->E = array();
        $this->loops = array();
        $front = false;
        $header = false;

        foreach (preg_split('/\r\n|\r|\n/', $src) as $raw) {
            $line = trim($raw);
            if (!$header && $line === '---') {
                $front = !$front;
                continue;
            }
            if ($front || $line === '' || strpos($line, '%%') === 0) {
                continue;
            }
            foreach ($this->splitStatements($line) as $st) {
                $st = trim($st);
                if ($st === '') {
                    continue;
                }
                if (!$header) {
                    if (!preg_match('/^(?:graph|flowchart)(?:\s+(TD|TB|BT|LR|RL))?$/i', $st, $m)) {
                        return false;
                    }
                    $d = empty($m[1]) ? 'TD' : strtoupper($m[1]);
                    $this->dir = ($d === 'TB') ? 'TD' : $d;
                    $header = true;
                    continue;
                }
                if (preg_match('/^(classDef|class|style|linkStyle|click|subgraph|end|direction|accTitle|accDescr)\b/i', $st)) {
                    continue;
                }
                $this->statement($st);
            }
        }
        return $header;
    }

    /** Divide una riga sui ';' che non stanno dentro parentesi o virgolette. */
    private function splitStatements($line)
    {
        $out = array();
        $buf = '';
        $depth = 0;
        $q = false;
        $n = strlen($line);
        for ($i = 0; $i < $n; $i++) {
            $ch = $line[$i];
            if ($ch === '"') {
                $q = !$q;
            } elseif (!$q) {
                if ($ch === '[' || $ch === '(' || $ch === '{') {
                    $depth++;
                } elseif (($ch === ']' || $ch === ')' || $ch === '}') && $depth > 0) {
                    $depth--;
                } elseif ($ch === ';' && $depth === 0) {
                    $out[] = $buf;
                    $buf = '';
                    continue;
                }
            }
            $buf .= $ch;
        }
        $out[] = $buf;
        return $out;
    }

    private function statement($s)
    {
        $pos = 0;
        $left = $this->group($s, $pos);
        if (!$left) {
            return;
        }
        while (($edge = $this->edge($s, $pos)) !== null) {
            $right = $this->group($s, $pos);
            if (!$right) {
                break;
            }
            if ($edge['style'] !== 0) {
                foreach ($left as $a) {
                    foreach ($right as $b) {
                        $e = $edge;
                        $e['from'] = $a;
                        $e['to'] = $b;
                        $e['rev'] = false;
                        if ($a === $b) {
                            $this->loops[$a][] = $e['label'];
                        } else {
                            $this->E[] = $e;
                        }
                    }
                }
            }
            $left = $right;
        }
    }

    private function group($s, &$pos)
    {
        $out = array();
        while (true) {
            $i = $this->node($s, $pos);
            if ($i === null) {
                break;
            }
            $out[] = $i;
            if (!preg_match('/\G\s*&\s*/', $s, $m, 0, $pos)) {
                break;
            }
            $pos += strlen($m[0]);
        }
        return $out;
    }

    private function node($s, &$pos)
    {
        if (!preg_match('/\G\s*([\p{L}\p{N}_]+)/u', $s, $m, 0, $pos)) {
            return null;
        }
        $pos += strlen($m[0]);
        $id = $m[1];
        $label = null;
        $shape = 'square';
        foreach (self::$SHAPES as $sh) {
            $o = $sh[0];
            if (substr($s, $pos, strlen($o)) !== $o) {
                continue;
            }
            $start = $pos + strlen($o);
            $from = $start;
            if (isset($s[$start]) && $s[$start] === '"') {
                $qe = strpos($s, '"', $start + 1);
                if ($qe !== false) {
                    $from = $qe + 1;
                }
            }
            $best = false;
            $bl = 0;
            foreach ($sh[1] as $c) {
                $p = strpos($s, $c, $from);
                if ($p !== false && ($best === false || $p < $best)) {
                    $best = $p;
                    $bl = strlen($c);
                }
            }
            if ($best === false) {
                continue;
            }
            $label = substr($s, $start, $best - $start);
            $pos = $best + $bl;
            $shape = $sh[2];
            break;
        }
        if (!isset($this->ids[$id])) {
            $this->ids[$id] = count($this->V);
            $this->V[] = array('id' => $id, 'lines' => array($id), 'shape' => 'square', 'dummy' => false);
        }
        $i = $this->ids[$id];
        if ($label !== null) {
            $this->V[$i]['lines'] = $this->cleanLabel($label);
            $this->V[$i]['shape'] = $shape;
        }
        return $i;
    }

    private function edge($s, &$pos)
    {
        // forma con testo in mezzo:  -- testo -->   == testo ==>   -. testo .->
        if (preg_match('/\G\s*(<)?(--|==|-\.)\s*([^\s\-=>|.][^|]*?)\s*(-{2,}|={2,}|\.+-)(>|[xo](?=\s))?/u', $s, $m, 0, $pos)) {
            $pos += strlen($m[0]);
            return $this->mkEdge(!empty($m[1]), $m[2] . $m[4], isset($m[5]) ? $m[5] : '', $m[3]);
        }
        // forma semplice, con etichetta opzionale fra barre:  -->|testo|
        if (preg_match('/\G\s*(<)?(~~~|-{2,}|={2,}|-\.+-)(>|[xo](?=\s))?(?:\s*\|([^|]*)\|)?/u', $s, $m, 0, $pos)) {
            $pos += strlen($m[0]);
            return $this->mkEdge(!empty($m[1]), $m[2], isset($m[3]) ? $m[3] : '', isset($m[4]) ? $m[4] : '');
        }
        return null;
    }

    private function mkEdge($startArrow, $body, $head, $label)
    {
        if ($body === '~~~') {
            $style = 0;
        } elseif (strpos($body, '=') !== false) {
            $style = self::S_THICK;
        } elseif (strpos($body, '.') !== false) {
            $style = self::S_DOTTED;
        } else {
            $style = self::S_NORMAL;
        }
        return array(
            'style' => $style,
            'hs'    => $startArrow ? '>' : '',
            'he'    => $head,
            'label' => trim(implode(' ', $this->cleanLabel($label))),
        );
    }

    private function cleanLabel($t)
    {
        $t = trim($t);
        if (strlen($t) >= 2 && $t[0] === '"' && substr($t, -1) === '"') {
            $t = substr($t, 1, -1);
        }
        if (strlen($t) >= 2 && $t[0] === '`' && substr($t, -1) === '`') {
            $t = substr($t, 1, -1);
        }
        $t = preg_replace('/<br\s*\/?>/i', "\n", $t);
        $t = str_replace('\\n', "\n", $t);
        $t = strip_tags($t);
        $t = preg_replace('/\bfa[bsr]?:fa-[\w-]+\s*/', '', $t);
        $t = preg_replace('/#(\d+);/', '&#$1;', $t);
        $t = preg_replace('/#([a-zA-Z]+);/', '&$1;', $t);
        $t = html_entity_decode($t, ENT_QUOTES, 'UTF-8');
        $out = array();
        foreach (explode("\n", $t) as $l) {
            $out[] = trim(preg_replace('/\s+/u', ' ', $l));
        }
        return $out ? $out : array('');
    }

    /* ===================================================================
     * Layout (a livelli, stile Sugiyama semplificato)
     * =================================================================== */

    private function layout()
    {
        $this->vert = ($this->dir === 'TD' || $this->dir === 'BT');
        $this->flip = ($this->dir === 'BT' || $this->dir === 'RL');
        $n = count($this->V);

        // 1. cicli: visita in profondità, gli archi verso un antenato vengono girati
        $adj = array_fill(0, $n, array());
        $indeg = array_fill(0, $n, 0);
        foreach ($this->E as $k => $e) {
            $adj[$e['from']][] = $k;
            $indeg[$e['to']]++;
        }
        $this->state = array_fill(0, $n, 0);
        $this->disc = array();
        $roots = array();
        for ($i = 0; $i < $n; $i++) {
            if ($indeg[$i] === 0) {
                $roots[] = $i;
            }
        }
        for ($i = 0; $i < $n; $i++) {
            $roots[] = $i;
        }
        foreach ($roots as $r) {
            if ($this->state[$r] === 0) {
                $this->dfs($r, $adj);
            }
        }

        // 2. livelli: cammino più lungo, poi le sorgenti scendono vicino ai figli
        $out = array_fill(0, $n, array());
        $inn = array_fill(0, $n, array());
        $dag = array();
        foreach ($this->E as $k => $e) {
            $a = $e['rev'] ? $e['to'] : $e['from'];
            $b = $e['rev'] ? $e['from'] : $e['to'];
            $dag[$k] = array($a, $b);
            $out[$a][] = $b;
            $inn[$b][] = $a;
        }
        $layer = array_fill(0, $n, 0);
        $deg = array();
        $q = array();
        for ($i = 0; $i < $n; $i++) {
            $deg[$i] = count($inn[$i]);
            if ($deg[$i] === 0) {
                $q[] = $i;
            }
        }
        while ($q) {
            $v = array_shift($q);
            foreach ($out[$v] as $w) {
                $layer[$w] = max($layer[$w], $layer[$v] + 1);
                if (--$deg[$w] === 0) {
                    $q[] = $w;
                }
            }
        }
        for ($i = 0; $i < $n; $i++) {
            if (!$inn[$i] && $out[$i]) {
                $min = PHP_INT_MAX;
                foreach ($out[$i] as $w) {
                    $min = min($min, $layer[$w]);
                }
                $layer[$i] = $min - 1;
            }
        }

        // 3. archi lunghi spezzati con nodi fittizi
        $this->seg = array();
        foreach ($dag as $k => $ab) {
            $prev = $ab[0];
            $span = $layer[$ab[1]] - $layer[$ab[0]];
            $list = array();
            for ($j = 1; $j < $span; $j++) {
                $d = count($this->V);
                $this->V[] = array('id' => '', 'lines' => array(), 'shape' => '', 'dummy' => true);
                $layer[$d] = $layer[$ab[0]] + $j;
                $list[] = array($prev, $d);
                $prev = $d;
            }
            $list[] = array($prev, $ab[1]);
            $cnt = count($list);
            foreach ($list as $j => $p) {
                $this->seg[] = array('u' => $p[0], 'v' => $p[1], 'k' => $k,
                                     'first' => $j === 0, 'last' => $j === $cnt - 1);
            }
        }
        $this->layer = $layer;
        $N = count($this->V);
        $maxL = max($layer);

        // 4. ordine dentro i livelli: baricentro + conteggio incroci
        $rank = array();
        foreach ($this->disc as $i => $v) {
            $rank[$v] = $i;
        }
        for ($v = 0; $v < $N; $v++) {
            if (!isset($rank[$v])) {
                $rank[$v] = $N + $v;
            }
        }
        $this->Lyr = array_fill(0, $maxL + 1, array());
        $byRank = range(0, $N - 1);
        usort($byRank, function ($a, $b) use ($rank) {
            return $rank[$a] - $rank[$b];
        });
        foreach ($byRank as $v) {
            $this->Lyr[$layer[$v]][] = $v;
        }
        $this->up = array_fill(0, $N, array());
        $this->down = array_fill(0, $N, array());
        foreach ($this->seg as $sg) {
            $this->up[$sg['v']][] = $sg['u'];
            $this->down[$sg['u']][] = $sg['v'];
        }
        $best = $this->Lyr;
        $bestC = $this->crossings();
        for ($it = 0; $it < 24 && $bestC > 0; $it++) {
            $this->sweep($it % 2 === 0);
            $c = $this->crossings();
            if ($c < $bestC) {
                $bestC = $c;
                $best = $this->Lyr;
            }
        }
        $this->Lyr = $best;

        // 5. dimensioni dei nodi (asse trasversale "cs", asse dei livelli "ms")
        $ins = array_fill(0, $N, 0);
        $outs = array_fill(0, $N, 0);
        foreach ($this->seg as $sg) {
            $outs[$sg['u']]++;
            $ins[$sg['v']]++;
        }
        $this->cs = array();
        $this->ms = array();
        for ($v = 0; $v < $N; $v++) {
            if ($this->V[$v]['dummy']) {
                $this->cs[$v] = 1;
                $this->ms[$v] = 0;
                continue;
            }
            $tw = 0;
            foreach ($this->V[$v]['lines'] as $l) {
                $tw = max($tw, self::w($l));
            }
            $nl = count($this->V[$v]['lines']);
            if ($this->vert) {
                $w = $tw + 4;
                $k = max($ins[$v], $outs[$v]);
                if ($k > 1) {
                    $w = max($w, 2 * $k + 3);
                }
                if ($w % 2 === 0) {
                    $w++;
                }
                $this->cs[$v] = $w;
                $this->ms[$v] = $nl + 2;
            } else {
                $h = max($nl + 2, max($ins[$v], $outs[$v]) + 2);
                if ($h % 2 === 0) {
                    $h++;
                }
                $this->cs[$v] = $h;
                $this->ms[$v] = $tw + 4;
            }
        }

        // 6. posizione sull'asse trasversale
        $gap = $this->opt['gap'] !== null ? (int) $this->opt['gap'] : ($this->vert ? 4 : 1);
        $this->x = array();
        foreach ($this->Lyr as $list) {
            $c = 0;
            foreach ($list as $v) {
                $this->x[$v] = $c;
                $c += $this->cs[$v] + $gap;
            }
        }
        for ($it = 0; $it < 8; $it++) {
            if ($it % 2 === 0) {
                for ($l = 1; $l <= $maxL; $l++) {
                    $this->place($l, $this->up, $gap);
                }
            } else {
                for ($l = $maxL - 1; $l >= 0; $l--) {
                    $this->place($l, $this->down, $gap);
                }
            }
        }
        for ($l = 1; $l <= $maxL; $l++) {
            $this->place($l, $this->up, $gap);
        }
        $min = min($this->x);
        foreach ($this->x as $v => $xx) {
            $this->x[$v] = $xx - $min;
        }

        // 7. porte: dove ogni segmento esce e dove entra
        $this->sc = array();
        $this->tc = array();
        $outL = array();
        $inL = array();
        foreach ($this->seg as $si => $sg) {
            $outL[$sg['u']][] = $si;
            $inL[$sg['v']][] = $si;
        }
        foreach ($outL as $u => $list) {
            $this->ports($u, $list, 'v', $this->sc);
        }
        foreach ($inL as $v => $list) {
            $this->ports($v, $list, 'u', $this->tc);
        }

        // 8. binari orizzontali per i segmenti piegati, gap per gap
        $this->track = array();
        $this->T = array_fill(0, max(1, $maxL), 0);
        $byGap = array();
        foreach ($this->seg as $si => $sg) {
            $byGap[$layer[$sg['u']]][] = $si;
        }
        foreach ($byGap as $l => $list) {
            $this->T[$l] = $this->assignTracks($list);
        }

        // 9. zona etichette
        $this->Lz = array_fill(0, max(1, $maxL), 0);
        $this->lpos = array();
        foreach ($byGap as $l => $list) {
            $this->Lz[$l] = $this->placeLabels($list);
        }

        // 10. coordinate sull'asse dei livelli
        $m = 0;
        $this->bandStart = array();
        $this->gapStart = array();
        for ($l = 0; $l <= $maxL; $l++) {
            $band = 1;
            foreach ($this->Lyr[$l] as $v) {
                $band = max($band, $this->ms[$v]);
            }
            $this->bandStart[$l] = $m;
            $m += $band;
            if ($l < $maxL) {
                $this->gapStart[$l] = $m;
                $m += max(1 + $this->T[$l] + $this->Lz[$l] + 1, $this->vert ? 2 : 3);
            }
        }
        $this->M = $m;
    }

    private function dfs($v, &$adj)
    {
        $this->state[$v] = 1;
        $this->disc[] = $v;
        foreach ($adj[$v] as $k) {
            $w = $this->E[$k]['to'];
            if ($this->state[$w] === 1) {
                $this->E[$k]['rev'] = true;
            } elseif ($this->state[$w] === 0) {
                $this->dfs($w, $adj);
            }
        }
        $this->state[$v] = 2;
    }

    private function positions()
    {
        $pos = array();
        foreach ($this->Lyr as $list) {
            foreach ($list as $i => $v) {
                $pos[$v] = $i;
            }
        }
        return $pos;
    }

    private function crossings()
    {
        $pos = $this->positions();
        $by = array();
        foreach ($this->seg as $sg) {
            $by[$this->layer[$sg['u']]][] = array($pos[$sg['u']], $pos[$sg['v']]);
        }
        $c = 0;
        foreach ($by as $list) {
            $n = count($list);
            for ($i = 0; $i < $n; $i++) {
                for ($j = $i + 1; $j < $n; $j++) {
                    if (($list[$i][0] - $list[$j][0]) * ($list[$i][1] - $list[$j][1]) < 0) {
                        $c++;
                    }
                }
            }
        }
        return $c;
    }

    private function sweep($downward)
    {
        $pos = $this->positions();
        $maxL = count($this->Lyr) - 1;
        $nb = $downward ? $this->up : $this->down;
        $ls = $downward ? range(1, max(1, $maxL)) : range(max(0, $maxL - 1), 0);
        foreach ($ls as $l) {
            if ($l > $maxL || ($downward && $l < 1)) {
                continue;
            }
            $bc = array();
            foreach ($this->Lyr[$l] as $v) {
                if ($nb[$v]) {
                    $s = 0;
                    foreach ($nb[$v] as $w) {
                        $s += $pos[$w];
                    }
                    $bc[$v] = $s / count($nb[$v]);
                } else {
                    $bc[$v] = $pos[$v];
                }
            }
            $cur = $pos;
            usort($this->Lyr[$l], function ($a, $b) use ($bc, $cur) {
                if ($bc[$a] == $bc[$b]) {
                    return $cur[$a] - $cur[$b];
                }
                return $bc[$a] < $bc[$b] ? -1 : 1;
            });
            foreach ($this->Lyr[$l] as $i => $v) {
                $pos[$v] = $i;
            }
        }
    }

    private function sep($a, $b, $gap)
    {
        return ($this->V[$a]['dummy'] || $this->V[$b]['dummy']) ? min($gap, 2) : $gap;
    }

    private function place($l, $nb, $gap)
    {
        $list = $this->Lyr[$l];
        $n = count($list);
        if ($n === 0) {
            return;
        }
        $d = array();
        foreach ($list as $i => $v) {
            if ($nb[$v]) {
                $s = 0;
                foreach ($nb[$v] as $w) {
                    $s += $this->x[$w] + ($this->cs[$w] - 1) / 2;
                }
                $d[$i] = (int) round($s / count($nb[$v]) - ($this->cs[$v] - 1) / 2);
            } else {
                $d[$i] = $this->x[$v];
            }
        }
        $Lp = array();
        $Rp = array();
        for ($i = 0; $i < $n; $i++) {
            $Lp[$i] = $i ? max($d[$i], $Lp[$i - 1] + $this->cs[$list[$i - 1]] + $this->sep($list[$i - 1], $list[$i], $gap)) : $d[$i];
        }
        for ($i = $n - 1; $i >= 0; $i--) {
            $Rp[$i] = $i < $n - 1 ? min($d[$i], $Rp[$i + 1] - $this->cs[$list[$i]] - $this->sep($list[$i], $list[$i + 1], $gap)) : $d[$i];
        }
        foreach ($list as $i => $v) {
            $f = (int) floor(($Lp[$i] + $Rp[$i]) / 2);
            if ($i) {
                $p = $list[$i - 1];
                $f = max($f, $this->x[$p] + $this->cs[$p] + $this->sep($p, $v, $gap));
            }
            $this->x[$v] = $f;
        }
    }

    private function center($v)
    {
        return $this->x[$v] + ($this->cs[$v] - 1) / 2;
    }

    private function ports($v, $list, $other, &$arr)
    {
        $seg = $this->seg;
        $cen = array();
        foreach ($list as $si) {
            $cen[$si] = $this->center($seg[$si][$other]);
        }
        usort($list, function ($a, $b) use ($cen) {
            $ca = $cen[$a];
            $cb = $cen[$b];
            return $ca == $cb ? $a - $b : ($ca < $cb ? -1 : 1);
        });
        $k = count($list);
        $s = $this->cs[$v];
        $inner = $s - 2;
        $mid = (int) $this->center($v);
        if ($this->V[$v]['dummy'] || $k === 1 || $inner < ($this->vert ? 2 * $k + 1 : $k)) {
            foreach ($list as $si) {
                $arr[$si] = $mid;
            }
            return;
        }
        if (!$this->vert) {
            // righe adiacenti, centrate sul nodo
            $start = $mid - (int) floor(($k - 1) / 2);
            foreach ($list as $i => $si) {
                $arr[$si] = $start + $i;
            }
            return;
        }
        foreach ($list as $i => $si) {
            $arr[$si] = $this->x[$v] + 1 + (int) floor(($i + 1) * $inner / ($k + 1));
        }
    }

    private function iv($si)
    {
        return array(min($this->sc[$si], $this->tc[$si]), max($this->sc[$si], $this->tc[$si]));
    }

    private function assignTracks($list)
    {
        $bent = array();
        foreach ($list as $si) {
            if ($this->sc[$si] !== $this->tc[$si]) {
                $bent[] = $si;
            }
        }
        if (!$bent) {
            return 0;
        }
        $span = array();
        foreach ($bent as $si) {
            $span[$si] = abs($this->sc[$si] - $this->tc[$si]);
        }
        usort($bent, function ($a, $b) use ($span) {
            $d = $span[$a] - $span[$b];
            return $d ? $d : $a - $b;
        });
        // b deve stare sopra a se la verticale d'uscita di b cade dove arriva a
        $pred = array();
        foreach ($bent as $a) {
            $pred[$a] = array();
            foreach ($bent as $b) {
                if ($a !== $b && $this->tc[$a] === $this->sc[$b]) {
                    $pred[$a][] = $b;
                }
            }
        }
        $tracks = array();
        $done = array();
        $rem = $bent;
        while ($rem) {
            $pick = null;
            foreach ($rem as $idx => $a) {
                $ok = true;
                foreach ($pred[$a] as $b) {
                    if (!isset($done[$b])) {
                        $ok = false;
                        break;
                    }
                }
                if ($ok) {
                    $pick = $idx;
                    break;
                }
            }
            if ($pick === null) {
                reset($rem);
                $pick = key($rem);
            }
            $a = $rem[$pick];
            unset($rem[$pick]);
            $t = 0;
            foreach ($pred[$a] as $b) {
                if (isset($this->track[$b])) {
                    $t = max($t, $this->track[$b] + 1);
                }
            }
            while (isset($tracks[$t]) && $this->clash($tracks[$t], $a)) {
                $t++;
            }
            $tracks[$t][] = $a;
            $this->track[$a] = $t;
            $done[$a] = true;
        }
        return max(array_keys($tracks)) + 1;
    }

    private function clash($onTrack, $a)
    {
        list($alo, $ahi) = $this->iv($a);
        foreach ($onTrack as $b) {
            list($blo, $bhi) = $this->iv($b);
            if ($alo > $bhi + 1 || $ahi < $blo - 1) {
                continue;
            }
            $lo = max($alo, $blo);
            $hi = min($ahi, $bhi);
            if ($lo === $hi) {
                // si toccano in un punto solo: va bene se è la stessa porta (ramo o confluenza)
                if ($this->sc[$a] === $this->sc[$b] && $this->sc[$a] === $lo) {
                    continue;
                }
                if ($this->tc[$a] === $this->tc[$b] && $this->tc[$a] === $lo) {
                    continue;
                }
            }
            return true;
        }
        return false;
    }

    private function edgeLabel($si)
    {
        $sg = $this->seg[$si];
        return $sg['last'] ? $this->E[$sg['k']]['label'] : '';
    }

    private function placeLabels($list)
    {
        $labeled = array();
        foreach ($list as $si) {
            if ($this->edgeLabel($si) !== '') {
                $labeled[] = $si;
            }
        }
        if (!$labeled) {
            return 0;
        }
        if (!$this->vert) {
            $mw = 0;
            foreach ($labeled as $si) {
                $mw = max($mw, self::w($this->edgeLabel($si)));
            }
            return $mw + 4;
        }
        $obst = array();
        foreach ($list as $si) {
            $obst[] = $this->tc[$si];
        }
        $tc = $this->tc;
        usort($labeled, function ($a, $b) use ($tc) {
            return $tc[$a] - $tc[$b];
        });
        $rows = array();
        foreach ($labeled as $si) {
            $w = self::w($this->edgeLabel($si));
            $c = $this->tc[$si];
            $placed = false;
            for ($r = 0; $r < count($labeled) && !$placed; $r++) {
                foreach (array(array($c + 2, $c + 1 + $w), array($c - 1 - $w, $c - 2)) as $cand) {
                    list($lo, $hi) = $cand;
                    $ok = true;
                    foreach ($obst as $o) {
                        if ($o !== $c && $o >= $lo - 1 && $o <= $hi + 1) {
                            $ok = false;
                            break;
                        }
                    }
                    if ($ok && isset($rows[$r])) {
                        foreach ($rows[$r] as $iv) {
                            if (!($hi < $iv[0] - 1 || $lo > $iv[1] + 1)) {
                                $ok = false;
                                break;
                            }
                        }
                    }
                    if ($ok) {
                        $rows[$r][] = array($lo, $hi);
                        $this->lpos[$si] = array($r, $lo);
                        $placed = true;
                        break;
                    }
                }
            }
            if (!$placed) {
                $r = count($rows);
                $rows[$r][] = array($c + 2, $c + 1 + $w);
                $this->lpos[$si] = array($r, $c + 2);
            }
        }
        return count($rows);
    }

    /* ===================================================================
     * Disegno
     * =================================================================== */

    private function scr($m, $c)
    {
        $mm = $this->flip ? $this->M - 1 - $m : $m;
        return $this->vert ? array($mm, $c) : array($c, $mm);
    }

    private function bits($r, $c, $b, $st)
    {
        if (!$b) {
            return;
        }
        $this->mask[$r][$c] = (isset($this->mask[$r][$c]) ? $this->mask[$r][$c] : 0) | $b;
        $this->sty[$r][$c] = (isset($this->sty[$r][$c]) ? $this->sty[$r][$c] : 0) | $st;
    }

    private function put($r, $c, $ch)
    {
        $this->ov[$r][$c] = $ch;
    }

    private function line($a, $b, $st)
    {
        list($r1, $c1) = $this->scr($a[0], $a[1]);
        list($r2, $c2) = $this->scr($b[0], $b[1]);
        if ($r1 === $r2) {
            $lo = min($c1, $c2);
            $hi = max($c1, $c2);
            for ($c = $lo; $c <= $hi; $c++) {
                $this->bits($r1, $c, ($c > $lo ? self::L : 0) | ($c < $hi ? self::R : 0), $st);
            }
        } else {
            $lo = min($r1, $r2);
            $hi = max($r1, $r2);
            for ($r = $lo; $r <= $hi; $r++) {
                $this->bits($r, $c1, ($r > $lo ? self::U : 0) | ($r < $hi ? self::D : 0), $st);
            }
        }
    }

    private function head($h, $sign)
    {
        $a = $this->opt['ascii'];
        if ($h === 'x') {
            return $a ? 'x' : '×';
        }
        if ($h === 'o') {
            return $a ? 'o' : '○';
        }
        $s = $this->flip ? -$sign : $sign;
        if ($this->vert) {
            return $s > 0 ? ($a ? 'v' : '▼') : ($a ? '^' : '▲');
        }
        return $s > 0 ? ($a ? '>' : '▶') : ($a ? '<' : '◀');
    }

    private function draw()
    {
        $this->mask = array();
        $this->sty = array();
        $this->ov = array();

        foreach ($this->seg as $si => $sg) {
            $this->drawSeg($si, $sg);
        }
        $borders = array();
        foreach ($this->V as $v => $node) {
            if (!$node['dummy']) {
                $this->drawBox($v, $borders);
            }
        }
        $this->tees($borders);
        foreach ($this->seg as $si => $sg) {
            $this->drawLabel($si, $sg);
        }
        foreach ($this->loops as $v => $labels) {
            $this->drawLoop($v, $labels);
        }
        return $this->compose();
    }

    private function drawSeg($si, $sg)
    {
        $u = $sg['u'];
        $v = $sg['v'];
        $e = $this->E[$sg['k']];
        $lu = $this->layer[$u];
        $sm = $this->V[$u]['dummy'] ? $this->bandStart[$lu] : $this->bandStart[$lu] + $this->ms[$u];
        $em = $this->bandStart[$this->layer[$v]] - 1;
        $sc = $this->sc[$si];
        $tc = $this->tc[$si];
        $pts = array(array($sm, $sc));
        if ($sc !== $tc) {
            $tm = $this->gapStart[$lu] + 1 + $this->track[$si];
            $pts[] = array($tm, $sc);
            $pts[] = array($tm, $tc);
        }
        $pts[] = array($em, $tc);
        for ($i = 0; $i + 1 < count($pts); $i++) {
            $this->line($pts[$i], $pts[$i + 1], $e['style']);
        }
        if ($sg['last'] && !$this->V[$v]['dummy']) {
            $h = $e['rev'] ? $e['hs'] : $e['he'];
            if ($h !== '') {
                list($r, $c) = $this->scr($em, $tc);
                $this->put($r, $c, $this->head($h, 1));
            }
        }
        if ($sg['first'] && !$this->V[$u]['dummy']) {
            $h = $e['rev'] ? $e['he'] : $e['hs'];
            if ($h !== '') {
                list($r, $c) = $this->scr($sm, $sc);
                $this->put($r, $c, $this->head($h, -1));
            }
        }
    }

    private function shapeChars($shape)
    {
        if ($this->opt['ascii']) {
            switch ($shape) {
                case 'round':   return array('.', '.', "'", "'", '-', '|', '|');
                case 'stadium':
                case 'circle':  return array('.', '.', "'", "'", '-', '(', ')');
                case 'sub':     return array('#', '#', '#', '#', '=', '#', '#');
                case 'diamond': return array('/', '\\', '\\', '/', '-', '<', '>');
                default:        return array('+', '+', '+', '+', '-', '|', '|');
            }
        }
        switch ($shape) {
            case 'round':   return array('╭', '╮', '╰', '╯', '─', '│', '│');
            case 'stadium':
            case 'circle':  return array('╭', '╮', '╰', '╯', '─', '(', ')');
            case 'sub':     return array('╔', '╗', '╚', '╝', '═', '║', '║');
            case 'diamond': return array('╱', '╲', '╲', '╱', '─', '<', '>');
            default:        return array('┌', '┐', '└', '┘', '─', '│', '│');
        }
    }

    private function boxRect($v)
    {
        $m0 = $this->bandStart[$this->layer[$v]];
        list($r1, $c1) = $this->scr($m0, $this->x[$v]);
        list($r2, $c2) = $this->scr($m0 + $this->ms[$v] - 1, $this->x[$v] + $this->cs[$v] - 1);
        return array(min($r1, $r2), min($c1, $c2), abs($c2 - $c1) + 1, abs($r2 - $r1) + 1);
    }

    private function drawBox($v, &$borders)
    {
        list($top, $left, $w, $h) = $this->boxRect($v);
        list($tl, $tr, $bl, $br, $hz, $vl, $vr) = $this->shapeChars($this->V[$v]['shape']);
        $bot = $top + $h - 1;
        $right = $left + $w - 1;
        for ($c = $left; $c <= $right; $c++) {
            $this->put($top, $c, $c === $left ? $tl : ($c === $right ? $tr : $hz));
            $this->put($bot, $c, $c === $left ? $bl : ($c === $right ? $br : $hz));
            if ($c !== $left && $c !== $right) {
                $borders[] = array($top, $c, -1, 0);
                $borders[] = array($bot, $c, 1, 0);
            }
        }
        $midR = $top + (int) floor($h / 2);
        $diam = $this->V[$v]['shape'] === 'diamond';
        $side = $this->opt['ascii'] ? '|' : '│';
        for ($r = $top + 1; $r < $bot; $r++) {
            $this->put($r, $left, ($diam && $r !== $midR) ? $side : $vl);
            $this->put($r, $right, ($diam && $r !== $midR) ? $side : $vr);
            $borders[] = array($r, $left, 0, -1);
            $borders[] = array($r, $right, 0, 1);
            for ($c = $left + 1; $c < $right; $c++) {
                $this->put($r, $c, ' ');
            }
        }
        $lines = $this->V[$v]['lines'];
        $r0 = $top + 1 + (int) floor(($h - 2 - count($lines)) / 2);
        foreach ($lines as $i => $txt) {
            $c0 = $left + 1 + (int) floor(($w - 2 - self::w($txt)) / 2);
            foreach (self::chars($txt) as $j => $ch) {
                $this->put($r0 + $i, $c0 + $j, $ch);
            }
        }
    }

    /** Dove una linea tocca il bordo di un riquadro, il bordo diventa una "T". */
    private function tees($borders)
    {
        $map = array(
            '─' => array('-1,0' => '┴', '1,0' => '┬'),
            '│' => array('0,-1' => '┤', '0,1' => '├'),
            '═' => array('-1,0' => '╧', '1,0' => '╤'),
            '║' => array('0,-1' => '╢', '0,1' => '╟'),
            '-' => array('-1,0' => '+', '1,0' => '+'),
            '|' => array('0,-1' => '+', '0,1' => '+'),
            '=' => array('-1,0' => '+', '1,0' => '+'),
        );
        foreach ($borders as $b) {
            list($r, $c, $dr, $dc) = $b;
            $ar = $r + $dr;
            $ac = $c + $dc;
            if (isset($this->ov[$ar][$ac]) || !isset($this->mask[$ar][$ac])) {
                continue;
            }
            $need = $dr !== 0 ? (self::U | self::D) : (self::L | self::R);
            if (!($this->mask[$ar][$ac] & $need)) {
                continue;
            }
            $ch = $this->ov[$r][$c];
            $key = $dr . ',' . $dc;
            if (isset($map[$ch][$key])) {
                $this->put($r, $c, $map[$ch][$key]);
            }
        }
    }

    private function drawLabel($si, $sg)
    {
        $txt = $this->edgeLabel($si);
        if ($txt === '') {
            return;
        }
        $l = $this->layer[$sg['u']];
        $zs = $this->gapStart[$l] + 1 + $this->T[$l];
        if ($this->vert) {
            list($row, $c0) = $this->lpos[$si];
            list($r) = $this->scr($zs + $row, 0);
            foreach (self::chars($txt) as $j => $ch) {
                $this->put($r, $c0 + $j, $ch);
            }
            return;
        }
        $tc = $this->tc[$si];
        list(, $ca) = $this->scr($zs, $tc);
        list(, $cb) = $this->scr($zs + $this->Lz[$l] - 1, $tc);
        $left = min($ca, $cb);
        $chars = self::chars(' ' . $txt . ' ');
        $c0 = $left + (int) floor(($this->Lz[$l] - count($chars)) / 2);
        foreach ($chars as $j => $ch) {
            $this->put($tc, $c0 + $j, $ch);
        }
    }

    private function drawLoop($v, $labels)
    {
        list($top, $left, $w, $h) = $this->boxRect($v);
        $txt = ($this->opt['ascii'] ? '<- ' : '↺ ') . implode(', ', array_filter($labels, 'strlen'));
        foreach (self::chars(rtrim($txt)) as $j => $ch) {
            $this->put($top + (int) floor($h / 2), $left + $w + 1 + $j, $ch);
        }
    }

    private function lineChar($m, $st)
    {
        $straightV = ($m & (self::L | self::R)) === 0;
        $straightH = ($m & (self::U | self::D)) === 0;
        if ($this->opt['ascii']) {
            if ($straightV) {
                return $st === self::S_DOTTED ? ':' : '|';
            }
            if ($straightH) {
                return $st === self::S_DOTTED ? '.' : ($st === self::S_THICK ? '=' : '-');
            }
            return '+';
        }
        if ($st === self::S_DOTTED) {
            if ($straightV) {
                return '┆';
            }
            if ($straightH) {
                return '┄';
            }
        }
        static $light = array(1 => '│', 2 => '│', 3 => '│', 4 => '─', 8 => '─', 12 => '─',
            10 => '┌', 6 => '┐', 9 => '└', 5 => '┘', 11 => '├', 7 => '┤', 14 => '┬', 13 => '┴', 15 => '┼');
        static $heavy = array(1 => '┃', 2 => '┃', 3 => '┃', 4 => '━', 8 => '━', 12 => '━',
            10 => '┏', 6 => '┓', 9 => '┗', 5 => '┛', 11 => '┣', 7 => '┫', 14 => '┳', 13 => '┻', 15 => '╋');
        return $st === self::S_THICK ? $heavy[$m] : $light[$m];
    }

    private function compose()
    {
        $rows = array_unique(array_merge(array_keys($this->mask), array_keys($this->ov)));
        if (!$rows) {
            return '';
        }
        $minR = min($rows);
        $maxR = max($rows);
        $minC = PHP_INT_MAX;
        $maxC = -PHP_INT_MAX;
        foreach (array($this->mask, $this->ov) as $g) {
            foreach ($g as $cols) {
                $minC = min($minC, min(array_keys($cols)));
                $maxC = max($maxC, max(array_keys($cols)));
            }
        }
        $out = array();
        for ($r = $minR; $r <= $maxR; $r++) {
            $s = '';
            for ($c = $minC; $c <= $maxC; $c++) {
                if (isset($this->ov[$r][$c])) {
                    $s .= $this->ov[$r][$c];
                } elseif (isset($this->mask[$r][$c])) {
                    $s .= $this->lineChar($this->mask[$r][$c], $this->sty[$r][$c]);
                } else {
                    $s .= ' ';
                }
            }
            $out[] = rtrim($s);
        }
        while ($out && end($out) === '') {
            array_pop($out);
        }
        return implode("\n", $out);
    }

    /* ===================================================================
     * Utilità UTF-8 senza mbstring
     * =================================================================== */

    private static function chars($s)
    {
        if ($s === '') {
            return array();
        }
        $a = preg_split('//u', $s, -1, PREG_SPLIT_NO_EMPTY);
        return $a === false ? str_split($s) : $a;
    }

    private static function w($s)
    {
        return count(self::chars($s));
    }
}
