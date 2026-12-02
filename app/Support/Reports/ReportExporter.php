<?php

namespace App\Support\Reports;

use RuntimeException;
use ZipArchive;

/**
 * Membuat file CSV dan XLSX minimal tanpa dependency tambahan ([12.13]).
 */
final class ReportExporter
{
    /**
     * @param  array<int, string>  $headers
     * @param  array<int, array<int, int|float|string|bool|null>>  $rows
     */
    public function csv(array $headers, array $rows): string
    {
        $stream = fopen('php://temp', 'r+');

        if ($stream === false) {
            throw new RuntimeException('Tidak dapat membuat file CSV.');
        }

        fwrite($stream, "\xEF\xBB\xBF");
        fputcsv($stream, $headers);

        foreach ($rows as $row) {
            fputcsv($stream, array_map($this->csvValue(...), $row));
        }

        rewind($stream);
        $content = stream_get_contents($stream);
        fclose($stream);

        if ($content === false) {
            throw new RuntimeException('Tidak dapat membaca file CSV.');
        }

        return $content;
    }

    /**
     * @param  array<int, string>  $headers
     * @param  array<int, array<int, int|float|string|bool|null>>  $rows
     */
    public function xlsx(string $sheetName, array $headers, array $rows): string
    {
        $path = tempnam(sys_get_temp_dir(), 'jameja-report-');

        if ($path === false) {
            throw new RuntimeException('Tidak dapat membuat file sementara XLSX.');
        }

        try {
            $zip = new ZipArchive;

            if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Tidak dapat membuat arsip XLSX.');
            }

            $zip->addFromString('[Content_Types].xml', $this->contentTypes());
            $zip->addFromString('_rels/.rels', $this->packageRelationships());
            $zip->addFromString('xl/workbook.xml', $this->workbook($sheetName));
            $zip->addFromString('xl/_rels/workbook.xml.rels', $this->workbookRelationships());
            $zip->addFromString('xl/worksheets/sheet1.xml', $this->worksheet($headers, $rows));
            $zip->close();

            $content = file_get_contents($path);

            if ($content === false) {
                throw new RuntimeException('Tidak dapat membaca arsip XLSX.');
            }

            return $content;
        } finally {
            if (file_exists($path)) {
                unlink($path);
            }
        }
    }

    private function csvValue(int|float|string|bool|null $value): string
    {
        if ($value === null) {
            return '';
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        $text = (string) $value;

        // Neutralize CSV formula prefixes when plain strings begin with formula triggers.
        if ($text !== '' && preg_match('/^[\t\r ]*[=+\-@\t\r]/', $text) === 1) {
            return "'".$text;
        }

        return $text;
    }

    private function sanitizeXmlText(string $value): string
    {
        $stripped = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $value) ?? $value;

        return htmlspecialchars($stripped, ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    private function contentTypes(): string
    {
        return <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">
    <Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>
    <Default Extension="xml" ContentType="application/xml"/>
    <Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>
    <Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>
</Types>
XML;
    }

    private function packageRelationships(): string
    {
        return <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
    <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>
</Relationships>
XML;
    }

    private function workbook(string $sheetName): string
    {
        $name = $this->sanitizeXmlText(
            mb_substr($sheetName !== '' ? $sheetName : 'Laporan', 0, 31),
        );

        return <<<XML
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">
    <sheets>
        <sheet name="{$name}" sheetId="1" r:id="rId1"/>
    </sheets>
</workbook>
XML;
    }

    private function workbookRelationships(): string
    {
        return <<<'XML'
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
    <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>
</Relationships>
XML;
    }

    /**
     * @param  array<int, string>  $headers
     * @param  array<int, array<int, int|float|string|bool|null>>  $rows
     */
    private function worksheet(array $headers, array $rows): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>';

        $xml .= $this->rowXml(1, $headers);

        foreach ($rows as $index => $row) {
            $xml .= $this->rowXml($index + 2, $row);
        }

        return $xml.'</sheetData></worksheet>';
    }

    /**
     * @param  array<int, int|float|string|bool|null>  $values
     */
    private function rowXml(int $rowNumber, array $values): string
    {
        $xml = '<row r="'.$rowNumber.'">';

        foreach ($values as $index => $value) {
            $cell = $this->columnName($index + 1).$rowNumber;

            if (is_int($value) || is_float($value)) {
                $xml .= '<c r="'.$cell.'"><v>'.$value.'</v></c>';

                continue;
            }

            if (is_bool($value)) {
                $xml .= '<c r="'.$cell.'" t="b"><v>'.($value ? '1' : '0').'</v></c>';

                continue;
            }

            $text = $this->sanitizeXmlText((string) ($value ?? ''));
            $xml .= '<c r="'.$cell.'" t="inlineStr"><is><t xml:space="preserve">'.$text.'</t></is></c>';
        }

        return $xml.'</row>';
    }

    private function columnName(int $index): string
    {
        $name = '';

        while ($index > 0) {
            $index--;
            $name = chr(65 + ($index % 26)).$name;
            $index = intdiv($index, 26);
        }

        return $name;
    }
}
