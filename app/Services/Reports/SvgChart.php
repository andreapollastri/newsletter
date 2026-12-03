<?php

namespace App\Services\Reports;

/**
 * Small charts drawn as SVG, for the reports that are printed: a PDF cannot run the charts of the
 * interface. Returned as data URIs, to be used as the source of an image.
 */
final class SvgChart
{
    /** The chart colours of the interface (light theme), in the same order: checked for colour-blind separation. */
    public const array COLOURS = ['#156cdd', '#00ab78', '#dc8900', '#9d57de', '#e93a4e'];

    /**
     * Lines over the same horizontal axis.
     *
     * @param  list<string>  $labels
     * @param  array<string, list<int|float>>  $series  name => values
     */
    public static function lines(array $labels, array $series, int $width = 720, int $height = 240): string
    {
        $left = 44;
        $right = 12;
        $top = 12;
        $bottom = 44;
        $plotWidth = $width - $left - $right;
        $plotHeight = $height - $top - $bottom;
        $count = max(1, count($labels));
        $max = max(1, ...array_map(fn (array $values): int|float => $values === [] ? 0 : max($values), array_values($series)));
        $step = self::niceStep($max / 4);
        $max = (int) (ceil($max / $step) * $step);

        $x = fn (int $index): float => $left + ($count === 1 ? $plotWidth / 2 : $plotWidth * $index / ($count - 1));
        $y = fn (int|float $value): float => $top + $plotHeight - $plotHeight * $value / $max;

        $svg = '';

        for ($tick = 0; $tick <= $max; $tick += $step) {
            $svg .= sprintf('<line x1="%d" y1="%.1f" x2="%d" y2="%.1f" stroke="#e5e7eb" stroke-width="1"/>', $left, $y($tick), $width - $right, $y($tick));
            $svg .= sprintf('<text x="%d" y="%.1f" font-size="10" fill="#6b7280" text-anchor="end">%s</text>', $left - 6, $y($tick) + 3, self::number($tick));
        }

        $every = max(1, (int) ceil($count / 8));

        foreach ($labels as $index => $label) {
            if ($index % $every === 0) {
                $svg .= sprintf('<text x="%.1f" y="%d" font-size="10" fill="#6b7280" text-anchor="middle">%s</text>', $x($index), $top + $plotHeight + 16, e($label));
            }
        }

        $legendX = $left;

        foreach (array_keys($series) as $position => $name) {
            $colour = self::COLOURS[$position % count(self::COLOURS)];
            $points = implode(' ', array_map(fn (int $index, int|float $value): string => sprintf('%.1f,%.1f', $x($index), $y($value)), array_keys($series[$name]), $series[$name]));

            $svg .= sprintf('<polyline points="%s" fill="none" stroke="%s" stroke-width="2"/>', $points, $colour);
            $svg .= sprintf('<rect x="%d" y="%d" width="10" height="10" fill="%s"/>', $legendX, $height - 14, $colour);
            $svg .= sprintf('<text x="%d" y="%d" font-size="11" fill="#374151">%s</text>', $legendX + 14, $height - 5, e($name));
            $legendX += 30 + (int) (mb_strlen($name) * 7.5);
        }

        return self::uri($width, $height, $svg);
    }

    /**
     * Horizontal bars, one per row, longest for the largest value.
     *
     * @param  list<array{label: string, value: int|float, note?: string}>  $rows
     */
    public static function bars(array $rows, int $width = 720, string $colour = self::COLOURS[0]): string
    {
        $rowHeight = 24;
        $labelWidth = (int) ($width * 0.36);
        $noteWidth = 96;
        $barWidth = $width - $labelWidth - $noteWidth - 12;
        $height = max($rowHeight, count($rows) * $rowHeight);
        $max = max(1, ...array_map(fn (array $row): int|float => $row['value'], $rows ?: [['value' => 0]]));
        $svg = '';

        foreach (array_values($rows) as $index => $row) {
            $y = $index * $rowHeight;
            $label = mb_strlen($row['label']) > 44 ? mb_substr($row['label'], 0, 43).'…' : $row['label'];

            $svg .= sprintf('<text x="0" y="%d" font-size="11" fill="#111827">%s</text>', $y + 16, e($label));
            $svg .= sprintf('<rect x="%d" y="%d" width="%d" height="14" fill="#f3f4f6"/>', $labelWidth, $y + 5, $barWidth);
            $svg .= sprintf('<rect x="%d" y="%d" width="%.1f" height="14" fill="%s"/>', $labelWidth, $y + 5, $barWidth * $row['value'] / $max, $colour);
            $svg .= sprintf('<text x="%d" y="%d" font-size="11" fill="#374151" text-anchor="end">%s</text>', $width, $y + 16, e($row['note'] ?? self::number($row['value'])));
        }

        return self::uri($width, $height, $svg);
    }

    /**
     * Seven rows of twenty-four cells, darker where there is more.
     *
     * @param  list<list<int>>  $grid
     * @param  list<string>  $rowLabels
     */
    public static function heatmap(array $grid, array $rowLabels, int $width = 720): string
    {
        $labelWidth = 44;
        $cell = ($width - $labelWidth) / 24;
        $rowHeight = 20;
        $height = 7 * $rowHeight + 18;
        $max = max(1, ...array_map(fn (array $row): int => max($row ?: [0]), $grid ?: [[0]]));
        $svg = '';

        foreach ($grid as $day => $hours) {
            $svg .= sprintf('<text x="0" y="%d" font-size="10" fill="#6b7280">%s</text>', $day * $rowHeight + 14, e($rowLabels[$day] ?? ''));

            foreach ($hours as $hour => $value) {
                $svg .= sprintf('<rect x="%.1f" y="%d" width="%.1f" height="%d" fill="#156cdd" fill-opacity="%.2f"/>', $labelWidth + $hour * $cell, $day * $rowHeight + 1, $cell - 2, $rowHeight - 3, $value === 0 ? 0.05 : 0.15 + 0.85 * $value / $max);
            }
        }

        foreach ([0, 3, 6, 9, 12, 15, 18, 21] as $hour) {
            $svg .= sprintf('<text x="%.1f" y="%d" font-size="10" fill="#6b7280">%02d</text>', $labelWidth + $hour * $cell, $height - 3, $hour);
        }

        return self::uri($width, $height, $svg);
    }

    private static function niceStep(float $rough): int
    {
        $magnitude = 10 ** floor(log10(max(1, $rough)));

        foreach ([1, 2, 5, 10] as $factor) {
            if ($rough <= $factor * $magnitude) {
                return (int) max(1, $factor * $magnitude);
            }
        }

        return (int) max(1, 10 * $magnitude);
    }

    private static function number(int|float $value): string
    {
        return match (true) {
            $value >= 1_000_000 => rtrim(rtrim(number_format($value / 1_000_000, 1, '.', ''), '0'), '.').'M',
            $value >= 10_000 => rtrim(rtrim(number_format($value / 1_000, 1, '.', ''), '0'), '.').'k',
            default => (string) (is_float($value) && floor($value) !== $value ? round($value, 1) : (int) $value),
        };
    }

    private static function uri(int $width, int $height, string $content): string
    {
        $svg = sprintf('<svg xmlns="http://www.w3.org/2000/svg" width="%d" height="%d" viewBox="0 0 %d %d" font-family="DejaVu Sans, Helvetica, Arial, sans-serif">%s</svg>', $width, $height, $width, $height, $content);

        return 'data:image/svg+xml;base64,'.base64_encode($svg);
    }
}
