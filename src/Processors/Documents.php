<?php

declare(strict_types=1);

namespace Filevora\Processors;

/** PDF text, CSV and XLSX normalization, and optional qpdf or Ghostscript edits. */
final class Documents
{
    /** @return array{metadata:array<string,mixed>,pages:list<array<string,mixed>>,text:string} */
    public static function pdfText(string $bytes): array
    {
        if (str_contains($bytes, '/Encrypt')) {
            throw \Filevora\fail('PDF_ENCRYPTED');
        }
        $pages = [];
        $chunks = preg_split('/\/Type\s*\/Page(?!s)/', $bytes) ?: [];
        array_shift($chunks);
        if ($chunks === []) {
            $chunks = [$bytes];
        }
        $all = '';
        $number = 1;
        foreach ($chunks as $chunk) {
            $text = self::literalText($chunk);
            $width = 0.0;
            $height = 0.0;
            if (preg_match('/MediaBox\s*\[\s*[\d.]+\s+[\d.]+\s+([\d.]+)\s+([\d.]+)\s*\]/', $chunk, $box)) {
                $width = (float) $box[1];
                $height = (float) $box[2];
            }
            $pages[] = ['page' => $number, 'text' => $text, 'width' => $width, 'height' => $height];
            $all .= $text . "\n";
            $number++;
        }
        if (trim($all) === '') {
            $all = self::literalText($bytes);
            if ($pages === [] || ($pages[0]['text'] ?? '') === '') {
                $pages = [['page' => 1, 'text' => trim($all), 'width' => 0, 'height' => 0]];
            }
        }

        return [
            'metadata' => [
                'pageCount' => count($pages),
                'title' => null,
                'author' => null,
                'producer' => null,
            ],
            'pages' => $pages,
            'text' => trim($all),
        ];
    }

    private static function literalText(string $chunk): string
    {
        $text = '';
        if (preg_match_all('/\((?:\\\\.|[^\\\\)])*\)\s*Tj/', $chunk, $matches)) {
            foreach ($matches[0] as $match) {
                $inner = substr($match, 1, strrpos($match, ')') - 1);
                $text .= stripcslashes($inner) . ' ';
            }
        }

        return trim($text);
    }

    /** @param array<string, array{type?:string,required?:bool}> $columns @return array{rows:list<array<string,mixed>>,errors:list<array<string,mixed>>,rowsRead:int,rowsAccepted:int,rowsRejected:int} */
    public static function csv(string $bytes, array $columns, string $invalidRows): array
    {
        $lines = preg_split("/\r\n|\n|\r/", $bytes) ?: [];
        $header = str_getcsv((string) array_shift($lines));
        $rows = [];
        $errors = [];
        $read = 0;
        $accepted = 0;
        $rejected = 0;
        $lineNo = 1;
        foreach ($lines as $line) {
            if (trim($line) === '') {
                continue;
            }
            $lineNo++;
            $read++;
            $cells = str_getcsv($line);
            $row = [];
            $bad = false;
            foreach ($header as $index => $name) {
                $name = trim((string) $name);
                $value = $cells[$index] ?? '';
                $rule = $columns[$name] ?? null;
                if (is_array($rule)) {
                    $checked = self::checkCell($value, $rule);
                    if ($checked !== null) {
                        $bad = true;
                        $errors[] = ['row' => $lineNo, 'column' => $name, 'code' => $checked, 'valuePreview' => substr($value, 0, 80)];
                    }
                }
                $row[$name] = $value;
            }
            if ($bad) {
                $rejected++;
                if ($invalidRows === 'fail') {
                    throw \Filevora\fail('SCHEMA_VALIDATION_FAILED', ['context' => ['errors' => $errors]]);
                }
                continue;
            }
            $accepted++;
            $rows[] = $row;
        }

        return ['rows' => $rows, 'errors' => $errors, 'rowsRead' => $read, 'rowsAccepted' => $accepted, 'rowsRejected' => $rejected];
    }

    /** @param array{type?:string,required?:bool} $rule */
    private static function checkCell(string $value, array $rule): ?string
    {
        if (($rule['required'] ?? false) && trim($value) === '') {
            return 'required';
        }
        if (trim($value) === '') {
            return null;
        }
        $type = $rule['type'] ?? 'string';
        if ($type === 'number' && !is_numeric($value)) {
            return 'type';
        }
        if ($type === 'boolean' && !in_array(strtolower($value), ['true', 'false', '1', '0'], true)) {
            return 'type';
        }
        if ($type === 'email' && !filter_var($value, FILTER_VALIDATE_EMAIL)) {
            return 'type';
        }
        if ($type === 'date' && strtotime($value) === false) {
            return 'type';
        }

        return null;
    }

    /** @return list<list<string>> */
    public static function xlsxRows(string $bytes, ?string $sheet): array
    {
        if (!class_exists(\ZipArchive::class)) {
            throw \Filevora\fail('PROCESSOR_UNAVAILABLE', ['message' => 'XLSX needs the zip extension.']);
        }
        $tmp = tempnam(sys_get_temp_dir(), 'fvx');
        if ($tmp === false) {
            throw \Filevora\fail('STORAGE_UNAVAILABLE');
        }
        file_put_contents($tmp, $bytes);
        $zip = new \ZipArchive();
        if ($zip->open($tmp) !== true) {
            @unlink($tmp);
            throw \Filevora\fail('UNSUPPORTED_MIME');
        }
        $shared = [];
        $sharedXml = $zip->getFromName('xl/sharedStrings.xml');
        if (is_string($sharedXml)) {
            if (preg_match_all('/<t[^>]*>(.*?)<\/t>/s', $sharedXml, $matches)) {
                foreach ($matches[1] as $text) {
                    $shared[] = html_entity_decode(strip_tags($text));
                }
            }
        }
        $sheetPath = 'xl/worksheets/sheet1.xml';
        if ($sheet !== null) {
            $workbook = $zip->getFromName('xl/workbook.xml') ?: '';
            if (preg_match('/name="' . preg_quote($sheet, '/') . '"[^>]*r:id="([^"]+)"/', $workbook, $id)) {
                $rels = $zip->getFromName('xl/_rels/workbook.xml.rels') ?: '';
                if (preg_match('/Id="' . preg_quote($id[1], '/') . '"[^>]*Target="([^"]+)"/', $rels, $target)) {
                    $sheetPath = 'xl/' . ltrim($target[1], '/');
                }
            }
        }
        $xml = $zip->getFromName($sheetPath) ?: '';
        $zip->close();
        @unlink($tmp);
        $rows = [];
        if (preg_match_all('/<row\b[^>]*>(.*?)<\/row>/s', $xml, $rowMatches)) {
            foreach ($rowMatches[1] as $rowXml) {
                $cells = [];
                if (preg_match_all('/<c\b([^>]*)>(.*?)<\/c>/s', $rowXml, $cellMatches, PREG_SET_ORDER)) {
                    foreach ($cellMatches as $cell) {
                        $type = '';
                        if (preg_match('/t="([^"]+)"/', $cell[1], $t)) {
                            $type = $t[1];
                        }
                        $value = '';
                        if (preg_match('/<v>(.*?)<\/v>/s', $cell[2], $v)) {
                            $value = $v[1];
                        }
                        if ($type === 's') {
                            $value = $shared[(int) $value] ?? '';
                        }
                        $cells[] = html_entity_decode($value);
                    }
                }
                $rows[] = $cells;
            }
        }

        return $rows;
    }

    public static function commandExists(string $binary): bool
    {
        return Media::available($binary);
    }

    /** @param list<string> $paths */
    public static function mergePdfs(array $paths, string $dest): void
    {
        if (self::commandExists('qpdf')) {
            $args = array_merge(['--empty', '--pages'], $paths, ['--', $dest]);
            Media::run('qpdf', $args, 60);

            return;
        }
        if (self::commandExists('gs')) {
            $args = array_merge(['-dBATCH', '-dNOPAUSE', '-q', '-sDEVICE=pdfwrite', '-sOutputFile=' . $dest], $paths);
            Media::run('gs', $args, 60);

            return;
        }
        throw \Filevora\fail('PROCESSOR_UNAVAILABLE', ['message' => 'PDF merge needs qpdf or ghostscript (gs).']);
    }

    /** @param list<int> $pages */
    public static function splitPdf(string $source, array $pages, string $dest): void
    {
        if ($pages === []) {
            throw \Filevora\fail('TRANSFORM_REJECTED', ['message' => 'A split range needs at least one page.']);
        }
        $spec = self::pageSpec($pages);
        if (self::commandExists('qpdf')) {
            Media::run('qpdf', [$source, '--pages', '.', $spec, '--', $dest], 60);

            return;
        }
        if (self::commandExists('gs')) {
            Media::run('gs', ['-dBATCH', '-dNOPAUSE', '-q', '-sDEVICE=pdfwrite', '-sPageList=' . $spec, '-sOutputFile=' . $dest, $source], 60);

            return;
        }
        throw \Filevora\fail('PROCESSOR_UNAVAILABLE', ['message' => 'PDF split needs qpdf or ghostscript (gs).']);
    }

    /** @param list<int> $pages */
    private static function pageSpec(array $pages): string
    {
        $pages = array_values(array_unique(array_map('intval', $pages)));
        sort($pages);
        $parts = [];
        $start = $pages[0];
        $prev = $pages[0];
        foreach (array_slice($pages, 1) as $page) {
            if ($page === $prev + 1) {
                $prev = $page;
                continue;
            }
            $parts[] = $start === $prev ? (string) $start : $start . '-' . $prev;
            $start = $prev = $page;
        }
        $parts[] = $start === $prev ? (string) $start : $start . '-' . $prev;

        return implode(',', $parts);
    }

    public static function removePdfPages(string $source, array $remove, string $dest): void
    {
        $info = self::pdfText(file_get_contents($source) ?: '');
        $count = max(1, count($info['pages']));
        $keep = [];
        $drop = array_flip(array_map('intval', $remove));
        for ($page = 1; $page <= $count; $page++) {
            if (!isset($drop[$page])) {
                $keep[] = $page;
            }
        }
        if ($keep === []) {
            throw \Filevora\fail('TRANSFORM_REJECTED', ['message' => 'pdf.removePages would remove every page.']);
        }
        self::splitPdf($source, $keep, $dest);
    }
}
