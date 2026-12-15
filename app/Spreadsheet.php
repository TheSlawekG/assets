<?php
declare(strict_types=1);

function assets_spreadsheet(string $filename, array $columns, iterable $rows): never
{
    $file = tempnam(sys_get_temp_dir(), 'assets-xlsx-');
    if ($file === false) throw new RuntimeException('Export storage is unavailable.');
    try {
        $zip = new ZipArchive();
        if ($zip->open($file, ZipArchive::OVERWRITE) !== true) throw new RuntimeException('Cannot create the export.');
        $office = 'http://schemas.openxmlformats.org/';
        $zip->addFromString('[Content_Types].xml', '<Types xmlns="'.$office.'package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            .'<Override PartName="/xl/worksheets/sheet.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>');
        $types = $office.'officeDocument/2006/relationships';
        $relations = $office.'package/2006/relationships';
        $zip->addFromString('_rels/.rels', '<Relationships xmlns="'.$relations.'"><Relationship Id="rId1" Type="'.$types.'/officeDocument" Target="xl/workbook.xml"/></Relationships>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<Relationships xmlns="'.$relations.'"><Relationship Id="rId1" Type="'.$types.'/worksheet" Target="worksheets/sheet.xml"/></Relationships>');
        $sheet = $office.'spreadsheetml/2006/main';
        $zip->addFromString('xl/workbook.xml', '<workbook xmlns="'.$sheet.'" xmlns:r="'.$types.'"><sheets><sheet name="Assets" sheetId="1" r:id="rId1"/></sheets></workbook>');
        $rowXml = static function (array $values): string {
            $cells = array_map(static function ($value): string {
                $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', (string)$value);
                return '<c t="inlineStr"><is><t xml:space="preserve">'.htmlspecialchars($value, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').'</t></is></c>';
            }, $values);
            return '<row>'.implode('', $cells).'</row>';
        };
        $xml = '<worksheet xmlns="'.$sheet.'"><sheetData>'.$rowXml(array_values($columns));
        foreach ($rows as $row) $xml .= $rowXml(array_map(static fn($key) => $row[$key] ?? '', array_keys($columns)));
        $zip->addFromString('xl/worksheets/sheet.xml', $xml.'</sheetData></worksheet>');
        if (!$zip->close()) throw new RuntimeException('Cannot save the export.');
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="'.$filename.'.xlsx"');
        header('Cache-Control: no-store');
        readfile($file);
    } finally {
        unlink($file);
    }
    exit;
}
