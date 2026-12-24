<?php
use Mpdf\Mpdf;
 function generatePdf($html, $header = null, $footer = null, $filename = 'document.pdf', $page_format = 'A4', $returnString = false)
{
    $margin_header = 0;
    $margin_footer = 0;
    if($header){
        $margin_header = 10;
    }
    if($footer){
        $margin_footer = 10;
    }

    $mpdf = new Mpdf([
        'default_font_size' => 12,
        'default_font' => 'dejavusans',
        'mode' => 'utf-8',
        'format' => $page_format,
        'setAutoTopMargin' => 'stretch',
        'setAutoBottomMargin' => 'stretch',
        'margin_left'               => 8,
        'margin_right'               => 8,
        'margin_top'                 => 8,
        'margin_bottom'              => 8,
        'margin_header'              => $margin_header,
        'margin_footer'              => $margin_footer,
    ]);

    if ($header) {
        $mpdf->SetHTMLHeader($header);
    }

    if ($footer) {
        $mpdf->SetHTMLFooter($footer);
    }

    $mpdf->SetDisplayMode('fullpage');
    $mpdf->WriteHTML($html);
    $mpdf->useSubstitutions = false;
    $mpdf->simpleTables = true;

    if ($returnString) {
        return $mpdf->Output($filename, 'S');
    }
    $mpdf->Output($filename, 'I');
}
