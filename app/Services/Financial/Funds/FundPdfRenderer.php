<?php

namespace App\Services\Financial\Funds;

use Illuminate\Http\Response;
use Illuminate\Support\Facades\File;
use Mpdf\Config\ConfigVariables;
use Mpdf\Config\FontVariables;
use Mpdf\Mpdf;

class FundPdfRenderer
{
    public static function render(
        string $view,
        array $data,
        string $filename,
        bool $download = false,
        string $format = 'A4-L',
    ): Response {
        $defaultConfig = (new ConfigVariables)->getDefaults();
        $defaultFonts = (new FontVariables)->getDefaults();

        $tempDir = storage_path('app/mpdf');
        File::ensureDirectoryExists($tempDir);

        $mpdf = new Mpdf([
            'mode' => 'utf-8',
            'format' => $format,
            'tempDir' => $tempDir,
            'margin_top' => 10,
            'margin_bottom' => 10,
            'margin_left' => 8,
            'margin_right' => 8,
            'default_font' => 'dejavusans',
            'autoScriptToLang' => true,
            'autoLangToFont' => true,
            'autoArabic' => true,
            'baseScript' => 1,
            'biDirectional' => true,
            'fontDir' => array_merge($defaultConfig['fontDir'], [storage_path('fonts')]),
            'fontdata' => $defaultFonts['fontdata'],
        ]);

        $mpdf->SetDirectionality('rtl');
        $mpdf->autoScriptToLang = true;
        $mpdf->autoLangToFont = true;

        $html = view($view, $data)->render();
        $html = preg_replace('/^\xEF\xBB\xBF/', '', $html) ?? $html;

        $mpdf->WriteHTML($html);

        $safeFilename = preg_replace('/[^A-Za-z0-9._-]/', '_', $filename) ?: 'fund-statement.pdf';
        $disposition = $download ? 'attachment' : 'inline';

        return response($mpdf->Output($safeFilename, 'S'), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => $disposition.'; filename="'.$safeFilename.'"',
        ]);
    }
}
