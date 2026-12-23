<?php
/**
 * Minimal PDF writer for report exports (no Composer on shared hosting).
 * Landscape A4, built-in Helvetica (WinAnsi), a title block and a paged table with a repeated header row.
 * Only plain text is supported; "₵" is written as "GHS". Good enough for printing and emailing reports.
 */

declare(strict_types=1);

final class Pdf
{
    private const W = 842.0;   // A4 landscape, points
    private const H = 595.0;
    private const M = 36.0;
    private array $pages = [];
    private string $buf = '';
    private float $y = 0;
    private int $pageNo = 0;

    public function __construct(private string $title, private string $subtitle = '', private string $footer = '')
    {
    }

    /** @param array<int, array{label:string, align?:string, width?:float}> $columns  @param array<int, array<int, string>> $rows */
    public function table(array $columns, array $rows, array $totals = []): string
    {
        $avail = self::W - 2 * self::M;
        $weights = array_map(static fn ($c) => (float) ($c['width'] ?? 1), $columns);
        $sum = array_sum($weights) ?: 1;
        $widths = array_map(static fn ($w) => $avail * $w / $sum, $weights);
        $fs = count($columns) > 9 ? 7.0 : 8.5;
        $rowH = $fs + 6;
        $this->newPage($columns, $widths, $fs);
        foreach ($rows as $i => $r) {
            if ($this->y - $rowH < self::M + 20) {
                $this->newPage($columns, $widths, $fs);
            }
            if ($i % 2 === 1) {
                $this->buf .= sprintf("0.96 0.97 0.96 rg %.2f %.2f %.2f %.2f re f 0 g\n", self::M, $this->y - $rowH + 3, $avail, $rowH);
            }
            $this->row($columns, $widths, $r, $fs, false);
            $this->y -= $rowH;
        }
        if ($totals) {
            if ($this->y - $rowH < self::M + 20) {
                $this->newPage($columns, $widths, $fs);
            }
            $this->buf .= sprintf("0.105 0.478 0.227 RG 0.8 w %.2f %.2f m %.2f %.2f l S 0 G\n", self::M, $this->y + 3, self::W - self::M, $this->y + 3);
            $this->row($columns, $widths, $totals, $fs, true);
        }
        $this->closePage();
        return $this->render();
    }

    private function newPage(array $columns, array $widths, float $fs): void
    {
        if ($this->pageNo > 0) {
            $this->closePage();
        }
        $this->pageNo++;
        $this->buf = '';
        $top = self::H - self::M;
        $this->text(self::M, $top - 14, $this->title, 15, true, [0.105, 0.478, 0.227]);
        if ($this->subtitle !== '') {
            $this->text(self::M, $top - 30, $this->subtitle, 9, false, [0.35, 0.35, 0.35]);
        }
        $this->y = $top - 52;
        $this->buf .= sprintf("0.105 0.478 0.227 rg %.2f %.2f %.2f %.2f re f 0 g\n", self::M, $this->y - $fs - 3, self::W - 2 * self::M, $fs + 8);
        $this->row($columns, $widths, array_map(static fn ($c) => $c['label'], $columns), $fs, true, [1, 1, 1]);
        $this->y -= $fs + 10;
    }

    private function closePage(): void
    {
        $this->text(self::M, self::M - 14, $this->footer, 7, false, [0.45, 0.45, 0.45]);
        $this->text(self::W - self::M - 60, self::M - 14, 'Page ' . $this->pageNo, 7, false, [0.45, 0.45, 0.45]);
        $this->pages[] = $this->buf;
        $this->buf = '';
    }

    private function row(array $columns, array $widths, array $cells, float $fs, bool $bold, array $rgb = [0, 0, 0]): void
    {
        $x = self::M;
        foreach ($columns as $i => $c) {
            $w = $widths[$i];
            $s = $this->fit((string) ($cells[$i] ?? ''), $w - 6, $fs);
            $tx = ($c['align'] ?? 'left') === 'right' ? $x + $w - 3 - $this->width($s, $fs) : $x + 3;
            $this->text($tx, $this->y - $fs + 1, $s, $fs, $bold, $rgb);
            $x += $w;
        }
    }

    private function text(float $x, float $y, string $s, float $size, bool $bold, array $rgb): void
    {
        if ($s === '') {
            return;
        }
        $this->buf .= sprintf("BT %.3f %.3f %.3f rg /%s %.1f Tf %.2f %.2f Td (%s) Tj ET\n", $rgb[0], $rgb[1], $rgb[2], $bold ? 'F2' : 'F1', $size, $x, $y, $this->esc($s));
    }

    /** Approximate Helvetica width (average glyph ≈ 0.52 em; digits 0.556). */
    private function width(string $s, float $size): float
    {
        $w = 0.0;
        foreach (str_split($this->ascii($s)) as $ch) {
            $w += match (true) {
                ctype_digit($ch) => 0.556, $ch === ' ' => 0.278, $ch === '.' || $ch === ',' => 0.278, ctype_upper($ch) => 0.667, default => 0.5,
            };
        }
        return $w * $size;
    }

    private function fit(string $s, float $max, float $size): string
    {
        $s = $this->ascii($s);
        if ($this->width($s, $size) <= $max) {
            return $s;
        }
        while ($s !== '' && $this->width($s . '..', $size) > $max) {
            $s = substr($s, 0, -1);
        }
        return $s . '..';
    }

    private function ascii(string $s): string
    {
        $s = str_replace(['₵', '—', '–', '…', '·', '’', '‘', '“', '”'], ['GHS ', '-', '-', '...', '-', "'", "'", '"', '"'], $s);
        $out = @iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $s);
        return $out === false ? preg_replace('/[^\x20-\x7E]/', '?', $s) : $out;
    }

    private function esc(string $s): string
    {
        return str_replace(['\\', '(', ')', "\r", "\n"], ['\\\\', '\\(', '\\)', ' ', ' '], $this->ascii($s));
    }

    private function render(): string
    {
        $objs = [];
        $objs[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objs[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $objs[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
        $kids = [];
        $n = 5;
        foreach ($this->pages as $content) {
            $pageId = $n++;
            $contentId = $n++;
            $kids[] = "$pageId 0 R";
            $objs[$pageId] = sprintf('<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.0f %.0f] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents %d 0 R >>', self::W, self::H, $contentId);
            $objs[$contentId] = '<< /Length ' . strlen($content) . " >>\nstream\n" . $content . "\nendstream";
        }
        $objs[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . count($kids) . ' >>';
        ksort($objs);
        $out = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($objs as $id => $body) {
            $offsets[$id] = strlen($out);
            $out .= "$id 0 obj\n$body\nendobj\n";
        }
        $xref = strlen($out);
        $max = max(array_keys($objs));
        $out .= "xref\n0 " . ($max + 1) . "\n0000000000 65535 f \n";
        for ($i = 1; $i <= $max; $i++) {
            $out .= isset($offsets[$i]) ? sprintf("%010d 00000 n \n", $offsets[$i]) : "0000000000 65535 f \n";
        }
        $out .= "trailer\n<< /Size " . ($max + 1) . " /Root 1 0 R /Info << /Title (" . $this->esc($this->title) . ") /Producer (SaaS POS) >> >>\nstartxref\n$xref\n%%EOF\n";
        return $out;
    }
}
