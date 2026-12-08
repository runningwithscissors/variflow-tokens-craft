<?php

declare(strict_types=1);

namespace BisonDigital\Variflow\Core\Change;

/**
 * Unified-diff text for the CP's "Copy patch" box. Line-based LCS with 3 lines of context.
 */
final class TextDiff
{
    public static function unified(string $before, string $after, string $label = 'tokens.json', int $context = 3): string
    {
        if ($before === $after) {
            return '';
        }
        $a = explode("\n", $before);
        $b = explode("\n", $after);
        $ops = self::lineOps($a, $b);

        // Group changes into hunks with context.
        $hunks = [];
        $n = count($ops);
        $i = 0;
        while ($i < $n) {
            if ($ops[$i][0] === ' ') {
                $i++;
                continue;
            }
            $start = max(0, $i - $context);
            $end = $i;
            while ($end < $n) {
                if ($ops[$end][0] !== ' ') {
                    $end++;
                    continue;
                }
                $run = $end;
                while ($run < $n && $ops[$run][0] === ' ') {
                    $run++;
                }
                if ($run >= $n || $run - $end > 2 * $context) {
                    $end = min($n, $end + $context);
                    break;
                }
                $end = $run;
            }
            $hunks[] = [$start, $end];
            $i = $end;
        }

        $out = "--- a/{$label}\n+++ b/{$label}\n";
        foreach ($hunks as [$start, $end]) {
            $aStart = $ops[$start][1];
            $bStart = $ops[$start][2];
            $aLen = $bLen = 0;
            $body = '';
            for ($k = $start; $k < $end; $k++) {
                [$tag, , , $line] = $ops[$k];
                $aLen += $tag !== '+' ? 1 : 0;
                $bLen += $tag !== '-' ? 1 : 0;
                $body .= $tag . $line . "\n";
            }
            $out .= sprintf("@@ -%d,%d +%d,%d @@\n", $aStart + 1, $aLen, $bStart + 1, $bLen) . $body;
        }

        return $out;
    }

    /**
     * @param list<string> $a
     * @param list<string> $b
     * @return list<array{0: string, 1: int, 2: int, 3: string}> [tag, line in a, line in b, text]
     */
    private static function lineOps(array $a, array $b): array
    {
        $prefix = 0;
        while ($prefix < count($a) && $prefix < count($b) && $a[$prefix] === $b[$prefix]) {
            $prefix++;
        }
        $suffix = 0;
        while ($suffix < count($a) - $prefix && $suffix < count($b) - $prefix && $a[count($a) - 1 - $suffix] === $b[count($b) - 1 - $suffix]) {
            $suffix++;
        }
        $am = array_slice($a, $prefix, count($a) - $prefix - $suffix);
        $bm = array_slice($b, $prefix, count($b) - $prefix - $suffix);

        // LCS table over the middle.
        $rows = count($am);
        $cols = count($bm);
        $lcs = array_fill(0, $rows + 1, array_fill(0, $cols + 1, 0));
        for ($x = $rows - 1; $x >= 0; $x--) {
            for ($y = $cols - 1; $y >= 0; $y--) {
                $lcs[$x][$y] = $am[$x] === $bm[$y] ? $lcs[$x + 1][$y + 1] + 1 : max($lcs[$x + 1][$y], $lcs[$x][$y + 1]);
            }
        }

        $ops = [];
        for ($k = 0; $k < $prefix; $k++) {
            $ops[] = [' ', $k, $k, $a[$k]];
        }
        $x = $y = 0;
        while ($x < $rows || $y < $cols) {
            if ($x < $rows && $y < $cols && $am[$x] === $bm[$y]) {
                $ops[] = [' ', $prefix + $x, $prefix + $y, $am[$x]];
                $x++;
                $y++;
            } elseif ($x < $rows && ($y >= $cols || $lcs[$x + 1][$y] >= $lcs[$x][$y + 1])) {
                $ops[] = ['-', $prefix + $x, $prefix + $y, $am[$x]];
                $x++;
            } else {
                $ops[] = ['+', $prefix + $x, $prefix + $y, $bm[$y]];
                $y++;
            }
        }
        for ($k = 0; $k < $suffix; $k++) {
            $ops[] = [' ', count($a) - $suffix + $k, count($b) - $suffix + $k, $a[count($a) - $suffix + $k]];
        }

        return $ops;
    }
}
