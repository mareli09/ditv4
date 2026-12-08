<?php

namespace App\Support;

use App\Services\LabelingService;

/**
 * Agreement and classification metrics for the validation reports (CLAUDE.md §23 B2, B3).
 * Works for any label set (effectiveness classes or sentiment labels).
 */
class Agreement
{
    /**
     * Confusion matrix (rows = reference, columns = compared) in the order of $labels.
     */
    public static function confusion(array $reference, array $compared, array $labels): array
    {
        $index = array_flip($labels);
        $cm = array_fill(0, count($labels), array_fill(0, count($labels), 0));
        foreach ($reference as $i => $r) {
            $c = $compared[$i] ?? null;
            if (isset($index[$r], $index[$c])) {
                $cm[$index[$r]][$index[$c]]++;
            }
        }

        return $cm;
    }

    /**
     * Accuracy, macro precision/recall/F1 and per-label precision/recall/F1/support of $compared against $reference.
     */
    public static function metrics(array $reference, array $compared, array $labels): array
    {
        $reference = array_values($reference);
        $compared = array_values($compared);
        $n = count($reference);
        $cm = self::confusion($reference, $compared, $labels);
        $perLabel = [];
        $p = $r = $f = [];
        foreach ($labels as $i => $label) {
            $tp = $cm[$i][$i];
            $support = array_sum($cm[$i]);
            $predicted = array_sum(array_column($cm, $i));
            $precision = $predicted ? $tp / $predicted : 0.0;
            $recall = $support ? $tp / $support : 0.0;
            $f1 = ($precision + $recall) > 0 ? 2 * $precision * $recall / ($precision + $recall) : 0.0;
            $perLabel[$label] = ['precision' => round($precision, 4), 'recall' => round($recall, 4),
                'f1' => round($f1, 4), 'support' => $support];
            $p[] = $precision;
            $r[] = $recall;
            $f[] = $f1;
        }
        $correct = 0;
        foreach ($labels as $i => $_) {
            $correct += $cm[$i][$i];
        }
        $k = count($labels);

        return [
            'n' => $n,
            'accuracy' => $n ? round($correct / $n, 4) : null,
            'precision_macro' => $n ? round(array_sum($p) / $k, 4) : null,
            'recall_macro' => $n ? round(array_sum($r) / $k, 4) : null,
            'f1_macro' => $n ? round(array_sum($f) / $k, 4) : null,
            'kappa' => self::cohenKappa($reference, $compared, $labels),
            'per_label' => $perLabel,
            'confusion_matrix' => $cm,
            'labels' => $labels,
        ];
    }

    /** Cohen's kappa between two label lists (same items, same order). */
    public static function cohenKappa(array $a, array $b, array $labels): ?float
    {
        $a = array_values($a);
        $b = array_values($b);
        $n = count($a);
        if ($n === 0) {
            return null;
        }
        $agree = 0;
        $ca = array_fill_keys($labels, 0);
        $cb = array_fill_keys($labels, 0);
        foreach ($a as $i => $x) {
            $y = $b[$i];
            $agree += $x === $y ? 1 : 0;
            if (isset($ca[$x])) {
                $ca[$x]++;
            }
            if (isset($cb[$y])) {
                $cb[$y]++;
            }
        }
        $po = $agree / $n;
        $pe = 0.0;
        foreach ($labels as $l) {
            $pe += ($ca[$l] / $n) * ($cb[$l] / $n);
        }

        return $pe >= 1.0 ? 1.0 : round(($po - $pe) / (1 - $pe), 4);
    }

    /**
     * Fleiss' kappa. $items: one array of labels per item (one label per rater; every item rated by the same
     * number of raters, at least 2).
     */
    public static function fleissKappa(array $items, array $labels): ?float
    {
        $items = array_values(array_filter($items, fn ($row) => count($row) >= 2));
        $N = count($items);
        if ($N === 0) {
            return null;
        }
        $m = count($items[0]);
        $items = array_values(array_filter($items, fn ($row) => count($row) === $m));
        $N = count($items);
        $totals = array_fill_keys($labels, 0);
        $pSum = 0.0;
        foreach ($items as $row) {
            $counts = array_fill_keys($labels, 0);
            foreach ($row as $label) {
                if (isset($counts[$label])) {
                    $counts[$label]++;
                    $totals[$label]++;
                }
            }
            $agreeing = 0;
            foreach ($counts as $c) {
                $agreeing += $c * ($c - 1);
            }
            $pSum += $agreeing / ($m * ($m - 1));
        }
        $pBar = $pSum / $N;
        $pe = 0.0;
        foreach ($totals as $t) {
            $pe += ($t / ($N * $m)) ** 2;
        }

        return $pe >= 1.0 ? 1.0 : round(($pBar - $pe) / (1 - $pe), 4);
    }

    /** Landis & Koch interpretation band (same bands as the labeling module). */
    public static function band(?float $kappa): string
    {
        return LabelingService::kappaBand($kappa);
    }
}
