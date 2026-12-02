<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\InvoiceTemplate;
use Symfony\Component\DependencyInjection\ParameterBag\ContainerBagInterface;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Fills a blank invoice PDF (Musterrechnung*.pdf, chosen via {@see InvoiceTemplate})
 * with a text overlay positioned in millimetres, using FPDI on top of TCPDF.
 */
class PdfService
{
    private ?\TCPDF $measure = null;

    public function __construct(private readonly ContainerBagInterface $params)
    {
    }

    /**
     * Breaks a text into lines no wider than $maxWidth mm, measured in the
     * font the overlay is written in (Helvetica 11). Breaks at spaces; a single
     * word wider than the column is split by characters.
     *
     * @return list<string>
     */
    public function wrap(string $text, float $maxWidth): array
    {
        if (null === $this->measure) {
            $this->measure = new \TCPDF();
            $this->measure->SetFont('Helvetica', '', 11);
        }
        $fits = fn (string $s): bool => $this->measure->GetStringWidth($s) <= $maxWidth;

        $lines   = [];
        $current = '';
        foreach (preg_split('/\s+/u', trim(self::printable($text))) ?: [] as $word) {
            $candidate = '' === $current ? $word : $current.' '.$word;
            if ($fits($candidate)) {
                $current = $candidate;
                continue;
            }
            if ('' !== $current) {
                $lines[] = $current;
            }
            // Ein Wort, das allein nicht in die Spalte passt, wird zerteilt.
            $current = '';
            foreach (mb_str_split($word) as $char) {
                if ('' !== $current && !$fits($current.$char)) {
                    $lines[] = $current;
                    $current = '';
                }
                $current .= $char;
            }
        }
        if ('' !== $current) {
            $lines[] = $current;
        }

        return $lines;
    }

    /**
     * @param array<int, list<array{x: int|float, y: int|float, text: string, B?: string, R?: string}>> $textOverlay
     *        keyed by page number; each entry positions a piece of text (mm).
     *
     * @return string the absolute path of the generated PDF
     */
    public function modifyPdf(array $textOverlay, string $outputFilename, InvoiceTemplate $template): string
    {
        $outputDir = $this->params->get('invoices_path');
        (new Filesystem())->mkdir($outputDir);

        $pdf = new \setasign\Fpdi\Tcpdf\Fpdi();
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);

        $templateFile = $this->params->get('pdf_template_path').$template->pdfFile();
        $pageCount    = $pdf->setSourceFile($templateFile);

        for ($pageNo = 1; $pageNo <= $pageCount; ++$pageNo) {
            $templateId = $pdf->importPage($pageNo);
            $size       = $pdf->getTemplateSize($templateId);

            $pdf->AddPage($size['orientation'], [$size['width'], $size['height']]);
            $pdf->useTemplate($templateId);

            if (!isset($textOverlay[$pageNo])) {
                continue;
            }

            $pdf->SetTextColor(0, 0, 0);
            foreach ($textOverlay[$pageNo] as $textItem) {
                $fontStyle = \array_key_exists('B', $textItem) ? 'B' : '';
                $pdf->SetFont('Helvetica', $fontStyle, 11);

                $x = $textItem['x'];
                // Right-align: shift x left by the rendered string width so the text ends at x.
                if (\array_key_exists('R', $textItem)) {
                    $x -= $pdf->GetStringWidth(self::printable($textItem['text']));
                }

                $pdf->SetXY($x, $textItem['y']);
                $pdf->Write(0, self::printable($textItem['text']), '', false, 'L');
            }
        }

        $outputPath = $outputDir.'Rechnung-'.$outputFilename.'.pdf';
        $pdf->Output($outputPath, 'F');

        return $outputPath;
    }

    /**
     * Helvetica as a core font only knows the Windows-1252 characters; anything
     * else ends up as "?" in the PDF. Arrows typed into a task are replaced by
     * plain-text equivalents; everything else the font lacks (status emojis like
     * ✅ ⏸ ⬜) is left out.
     */
    private static function printable(string $text): string
    {
        $text = strtr($text, [
            '→' => '->', '←' => '<-', '↔' => '<->', '⇒' => '=>', '⇐' => '<=', '⇔' => '<=>',
            '➔' => '->', '➜' => '->',
            "\u{2011}" => '-', "\u{00A0}" => ' ', "\u{202F}" => ' ',
        ]);
        $text = (string) preg_replace_callback(
            '/[^\x00-\x7F]/u',
            static fn (array $m): string => false === @iconv('UTF-8', 'Windows-1252', $m[0]) ? '' : $m[0],
            $text,
        );

        return (string) preg_replace('/ {2,}/', ' ', $text);
    }
}
