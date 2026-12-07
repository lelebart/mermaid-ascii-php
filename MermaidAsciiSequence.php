<?php
/**
 * Diagrammi di sequenza Mermaid → testo (PHP 5.6+, senza dipendenze).
 * Supporta: participant/actor (con "as"), ->> -->> -> --> -x --x -) --),
 * messaggi a sé stessi, Note over/left of/right of, autonumber,
 * loop/opt/alt/else/par/and/critical/break/rect come righe-intestazione.
 */
class MermaidAsciiSequence
{
    private $ascii;
    private $title = array(); // id => nome mostrato
    private $order = array();
    private $items = array();
    private $auto = false;

    public function __construct($ascii = false)
    {
        $this->ascii = (bool) $ascii;
    }

    public function summary()
    {
        $p = array();
        foreach ($this->items as $it) {
            if ($it['t'] === 'msg') {
                $p[] = $this->title[$it['a']] . ' → ' . $this->title[$it['b']] . ': ' . $it['text'];
            }
        }
        return 'Diagramma di sequenza: ' . ($p ? implode('; ', $p) : 'nessun messaggio');
    }

    public function render($src)
    {
        if (!$this->parse($src) || !$this->order) {
            return null;
        }
        return $this->draw();
    }

    private function part($id, $name = null)
    {
        if (!isset($this->title[$id])) {
            $this->title[$id] = $id;
            $this->order[] = $id;
        }
        if ($name !== null && $name !== '') {
            $this->title[$id] = $name;
        }
    }

    private function parse($src)
    {
        $head = false;
        $n = 0;
        foreach (preg_split('/\r\n|\r|\n/', $src) as $raw) {
            $l = trim($raw);
            if ($l === '' || strpos($l, '%%') === 0 || $l === '---') {
                continue;
            }
            if (!$head) {
                if (!preg_match('/^sequenceDiagram\b/i', $l)) {
                    return false;
                }
                $head = true;
                continue;
            }
            if (preg_match('/^(?:participant|actor)\s+(\S+?)(?:\s+as\s+(.+))?$/i', $l, $m)) {
                $this->part($m[1], isset($m[2]) ? $this->clean($m[2]) : null);
            } elseif (preg_match('/^autonumber\b/i', $l)) {
                $this->auto = true;
            } elseif (preg_match('/^note\s+(over|left of|right of)\s+([^:]+):\s*(.*)$/i', $l, $m)) {
                $ids = array_map('trim', explode(',', $m[2]));
                foreach ($ids as $i) {
                    $this->part($i);
                }
                $this->items[] = array('t' => 'note', 'pos' => strtolower($m[1]), 'ids' => $ids, 'text' => $this->clean($m[3]));
            } elseif (preg_match('/^(loop|opt|alt|else|par|and|critical|option|break|rect)\b\s*(.*)$/i', $l, $m)) {
                $k = strtolower($m[1]);
                $this->items[] = array('t' => 'sep', 'dashed' => in_array($k, array('else', 'and', 'option'), true),
                    'text' => $k . ($m[2] !== '' && $k !== 'rect' ? ' ' . $this->clean($m[2]) : ''));
            } elseif (preg_match('/^(?:end|activate|deactivate|title)\b/i', $l)) {
                continue;
            } elseif (preg_match('/^(\S+?)\s*(<<-->>|<<->>|-->>|->>|--x|-x|--\)|-\)|-->|->)\s*[+-]?(\S+?)\s*:\s*(.*)$/', $l, $m)) {
                $this->part($m[1]);
                $this->part($m[3]);
                $text = $this->clean($m[4]);
                if ($this->auto) {
                    $text = (++$n) . '. ' . $text;
                }
                $this->items[] = array('t' => 'msg', 'a' => $m[1], 'b' => $m[3], 'op' => $m[2], 'text' => $text);
            }
        }
        return $head;
    }

    private function clean($t)
    {
        $t = preg_replace('/<br\s*\/?>/i', ' ', $t);
        return trim(html_entity_decode(strip_tags($t), ENT_QUOTES, 'UTF-8'));
    }

    private static function chars($s)
    {
        $a = ($s === '') ? array() : preg_split('//u', $s, -1, PREG_SPLIT_NO_EMPTY);
        return $a === false ? str_split($s) : $a;
    }

    private static function w($s)
    {
        return count(self::chars($s));
    }

    private function draw()
    {
        $P = count($this->order);
        $idx = array_flip($this->order);
        $bw = array();
        foreach ($this->order as $i => $id) {
            $bw[$i] = self::w($this->title[$id]) + 4;
        }
        // distanza minima tra le linee verticali
        $gap = array();
        for ($i = 0; $i + 1 < $P; $i++) {
            $gap[$i] = (int) (ceil($bw[$i] / 2) + ceil($bw[$i + 1] / 2) + 2);
        }
        $spans = array();
        foreach ($this->items as $it) {
            if ($it['t'] === 'msg' && $it['a'] !== $it['b']) {
                $a = min($idx[$it['a']], $idx[$it['b']]);
                $b = max($idx[$it['a']], $idx[$it['b']]);
                $spans[] = array($a, $b, self::w($it['text']) + 4);
            } elseif ($it['t'] === 'note' && count($it['ids']) > 1) {
                $ii = array_map(function ($x) use ($idx) { return $idx[$x]; }, $it['ids']);
                $spans[] = array(min($ii), max($ii), self::w($it['text']) + 4);
            }
        }
        usort($spans, function ($x, $y) { return ($x[1] - $x[0]) - ($y[1] - $y[0]); });
        foreach ($spans as $s) {
            $have = 0;
            for ($k = $s[0]; $k < $s[1]; $k++) {
                $have += $gap[$k];
            }
            if ($have < $s[2]) {
                $gap[$s[1] - 1] += $s[2] - $have;
            }
        }
        $x = array();
        $x[0] = (int) floor($bw[0] / 2);
        for ($i = 1; $i < $P; $i++) {
            $x[$i] = $x[$i - 1] + $gap[$i - 1];
        }

        $g = array();
        $put = function ($r, $c, $ch) use (&$g) {
            $g[$r][$c] = $ch;
        };
        $text = function ($r, $c, $s) use (&$g) {
            foreach (MermaidAsciiSequence::splitChars($s) as $j => $ch) {
                $g[$r][$c + $j] = $ch;
            }
        };

        $A = $this->ascii;
        $V = $A ? '|' : '│';
        $H = $A ? '-' : '─';
        $D = $A ? '.' : '┈';
        $cx = $A ? '+' : '┌';

        // intestazioni
        foreach ($this->order as $i => $id) {
            $l = $x[$i] - (int) floor($bw[$i] / 2);
            $r = $l + $bw[$i] - 1;
            for ($c = $l; $c <= $r; $c++) {
                $edge = ($c === $l || $c === $r);
                $put(0, $c, $A ? ($edge ? '+' : '-') : ($c === $l ? '┌' : ($c === $r ? '┐' : '─')));
                $put(2, $c, $A ? ($edge ? '+' : '-') : ($c === $l ? '└' : ($c === $r ? '┘' : '─')));
            }
            $put(1, $l, $V);
            $put(1, $r, $V);
            $text(1, $l + 2, $this->title[$id]);
            $put(2, $x[$i], $A ? '+' : '┬');
        }

        $row = 3;
        $maxC = max($x) + 1;
        foreach ($this->order as $i => $_) {
            $maxC = max($maxC, $x[$i] + (int) ceil($bw[$i] / 2));
        }
        $life = array();
        $rowsOf = array();
        $first = 3;
        foreach ($this->items as $it) {
            $r0 = $row;
            if ($it['t'] === 'msg') {
                $a = $idx[$it['a']];
                $b = $idx[$it['b']];
                $dot = (strpos($it['op'], '--') === 0);
                $ln = $dot ? $D : $H;
                $op = $it['op'];
                $cross = ($op[strlen($op) - 1] === 'x');
                $async = ($op[strlen($op) - 1] === ')');
                $head = (substr($op, -2) === '>>');
                $bi = (strpos($op, '<<') === 0);
                if ($a === $b) {
                    $text($r0, $x[$a] + 2, $it['text']);
                    $maxC = max($maxC, $x[$a] + 4, $x[$a] + 2 + self::w($it['text']));
                    $put($r0 + 1, $x[$a], $A ? '+' : '├');
                    $put($r0 + 1, $x[$a] + 1, $ln);
                    $put($r0 + 1, $x[$a] + 2, $ln);
                    $put($r0 + 1, $x[$a] + 3, $A ? '+' : '┐');
                    $put($r0 + 2, $x[$a] + 3, $V);
                    $put($r0 + 3, $x[$a] + 3, $A ? '+' : '┘');
                    $put($r0 + 3, $x[$a] + 2, $ln);
                    $put($r0 + 3, $x[$a] + 1, $A ? '<' : '◄');
                    $row += 5;
                } else {
                    $lo = min($a, $b);
                    $hi = max($a, $b);
                    $right = ($a < $b);
                    $label = $it['text'];
                    $cw = $x[$hi] - $x[$lo] - 1;
                    $lc = $x[$lo] + 1 + (int) floor(($cw - self::w($label)) / 2);
                    $text($r0, max($x[$lo] + 2, $lc), $label);
                    for ($c = $x[$lo] + 1; $c < $x[$hi]; $c++) {
                        $put($r0 + 1, $c, $ln);
                    }
                    $hr = $A ? ($right ? '>' : '<') : ($right ? '►' : '◄');
                    $put($r0 + 1, $right ? $x[$hi] - 1 : $x[$lo] + 1, $cross ? ($A ? 'x' : '✕') : ($async ? ($A ? ')' : ')') : ($head ? $hr : $ln)));
                    if ($bi) {
                        $put($r0 + 1, $right ? $x[$lo] + 1 : $x[$hi] - 1, $A ? ($right ? '<' : '>') : ($right ? '◄' : '►'));
                    }
                    $put($r0 + 1, $x[$a], $A ? '+' : ($right ? '├' : '┤'));
                    $row += 3;
                }
            } elseif ($it['t'] === 'note') {
                $ii = array_map(function ($z) use ($idx) { return $idx[$z]; }, $it['ids']);
                $tw = self::w($it['text']) + 4;
                if ($it['pos'] === 'over') {
                    $mid = (int) floor((min($ii) !== max($ii) ? ($x[min($ii)] + $x[max($ii)]) / 2 : $x[$ii[0]]));
                    $l = max(0, min($mid - (int) floor($tw / 2), $x[min($ii)] - 1));
                    $tw = max($tw, $x[max($ii)] - $x[min($ii)] + 3);
                } elseif ($it['pos'] === 'left of') {
                    $l = max(0, $x[$ii[0]] - $tw - 1);
                } else {
                    $l = $x[$ii[0]] + 2;
                }
                for ($c = $l; $c < $l + $tw; $c++) {
                    $e = ($c === $l || $c === $l + $tw - 1);
                    $put($r0, $c, $A ? ($e ? '+' : '-') : ($c === $l ? '┌' : ($c === $l + $tw - 1 ? '┐' : '─')));
                    $put($r0 + 2, $c, $A ? ($e ? '+' : '-') : ($c === $l ? '└' : ($c === $l + $tw - 1 ? '┘' : '─')));
                    $put($r0 + 1, $c, ' ');
                }
                $put($r0 + 1, $l, $V);
                $put($r0 + 1, $l + $tw - 1, $V);
                $text($r0 + 1, $l + 2, $it['text']);
                $maxC = max($maxC, $l + $tw);
                $row += 4;
            } else { // sep
                $lab = '[' . $it['text'] . ']';
                $rowsOf[] = array($r0, $lab, $it['dashed']);
                $row += 2;
            }
        }
        $last = $row;
        // linee di vita
        for ($r = 3; $r <= $last; $r++) {
            foreach ($x as $c) {
                if (!isset($g[$r][$c])) {
                    $g[$r][$c] = $V;
                }
            }
        }
        // separatori: scritti sopra le linee, a tutta larghezza
        foreach ($rowsOf as $s) {
            $r = $s[0];
            for ($c = 0; $c < $maxC; $c++) {
                $g[$r][$c] = ($c === 0 || $c === $maxC - 1) ? ($A ? '+' : ($s[2] ? '├' : '├')) : ($s[2] ? ($A ? '.' : '┈') : $H);
            }
            foreach (self::chars($s[1]) as $j => $ch) {
                $g[$r][2 + $j] = $ch;
            }
            $g[$r][$maxC - 1] = $A ? '+' : '┤';
        }
        $out = array();
        for ($r = 0; $r <= $last; $r++) {
            $line = '';
            for ($c = 0; $c < $maxC; $c++) {
                $line .= isset($g[$r][$c]) ? $g[$r][$c] : ' ';
            }
            $out[] = rtrim($line);
        }
        while ($out && end($out) === '') {
            array_pop($out);
        }
        return implode("\n", $out);
    }

    /** @internal usata dalle closure (PHP 5.6) */
    public static function splitChars($s)
    {
        return self::chars($s);
    }
}
