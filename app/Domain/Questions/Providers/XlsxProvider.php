<?php

namespace App\Domain\Questions\Providers;

use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Http\UploadedFile;
use ZipArchive;

/** Reads one plain-value worksheet without extracting files or evaluating formulas. */
final class XlsxProvider extends AbstractFileProvider
{
    private const MAIN_NS = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

    private const REL_NS = 'http://schemas.openxmlformats.org/package/2006/relationships';

    private const OFFICE_REL_NS = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    private const MAX_ENTRY_BYTES = 4 * 1024 * 1024;

    private const MAX_EXPANDED_BYTES = 8 * 1024 * 1024;

    public function id(): string
    {
        return 'xlsx';
    }

    public function name(): string
    {
        return 'Excel (.xlsx)';
    }

    public function extensions(): array
    {
        return ['xlsx'];
    }

    public function parse(UploadedFile $file, int $maxRows = 500, int $maxFileKiB = 2048): array
    {
        $this->readFile($file, $maxFileKiB);
        if (! class_exists(ZipArchive::class)) {
            $this->fail('Excel import requires the PHP zip extension on the server.');
        }
        $zip = new ZipArchive;
        if ($zip->open($file->getRealPath(), ZipArchive::RDONLY) !== true) {
            $this->fail('Upload a valid, unencrypted .xlsx workbook.');
        }
        try {
            $this->checkArchive($zip);
            $book = $this->xml($this->entry($zip, 'xl/workbook.xml'));
            $bookPath = $this->xpath($book);
            $sheets = $bookPath->query('/s:workbook/s:sheets/s:sheet');
            if ($sheets->length !== 1) {
                $this->fail('Use a workbook with exactly one worksheet containing the question table.');
            }
            $sheetId = $sheets->item(0)->getAttributeNS(self::OFFICE_REL_NS, 'id');
            $relationships = $this->xml($this->entry($zip, 'xl/_rels/workbook.xml.rels'));
            $sheetFile = null;
            foreach ($relationships->getElementsByTagNameNS(self::REL_NS, 'Relationship') as $relationship) {
                if ($relationship->getAttribute('Id') === $sheetId
                    && $relationship->getAttribute('Type') === self::OFFICE_REL_NS.'/worksheet') {
                    $target = $relationship->getAttribute('Target');
                    if (preg_match('~\A(?:/xl/)?worksheets/[A-Za-z0-9_.-]+\.xml\z~', $target)) {
                        $sheetFile = str_starts_with($target, '/') ? substr($target, 1) : 'xl/'.$target;
                    }
                }
            }
            if ($sheetFile === null) {
                $this->fail('The workbook must reference a local worksheet in the standard Excel format.');
            }
            $shared = [];
            if ($zip->locateName('xl/sharedStrings.xml') !== false) {
                $stringsPath = $this->xpath($this->xml($this->entry($zip, 'xl/sharedStrings.xml')));
                $strings = $stringsPath->query('/s:sst/s:si');
                if ($strings->length > 50000) {
                    $this->fail('The workbook contains too many shared strings.');
                }
                foreach ($strings as $string) {
                    $shared[] = $this->richText($stringsPath, $string);
                }
            }

            return $this->worksheet($this->xml($this->entry($zip, $sheetFile)), $shared, $this->rowLimit($maxRows));
        } finally {
            $zip->close();
        }
    }

    public function template(): array
    {
        if (! class_exists(ZipArchive::class)) {
            $this->fail('Excel templates require the PHP zip extension on the server.');
        }
        $path = tempnam(sys_get_temp_dir(), 'catalogue-xlsx-');
        $zip = new ZipArchive;
        try {
            if ($zip->open($path, ZipArchive::OVERWRITE) !== true) {
                $this->fail('The Excel template could not be prepared.');
            }
            $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>');
            $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="'.self::REL_NS.'"><Relationship Id="rId1" Type="'.self::OFFICE_REL_NS.'/officeDocument" Target="xl/workbook.xml"/></Relationships>');
            $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8"?><workbook xmlns="'.self::MAIN_NS.'" xmlns:r="'.self::OFFICE_REL_NS.'"><sheets><sheet name="Questions" sheetId="1" r:id="rId1"/></sheets></workbook>');
            $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="'.self::REL_NS.'"><Relationship Id="rId1" Type="'.self::OFFICE_REL_NS.'/worksheet" Target="worksheets/sheet1.xml"/></Relationships>');
            $row = FileQuestionSchema::templateRow();
            $sheet = '<?xml version="1.0" encoding="UTF-8"?><worksheet xmlns="'.self::MAIN_NS.'"><sheetData>';
            foreach ([FileQuestionSchema::TEMPLATE_FIELDS, array_map(fn (string $field): mixed => $row[$field] ?? '', FileQuestionSchema::TEMPLATE_FIELDS)] as $index => $values) {
                $sheet .= '<row r="'.($index + 1).'">';
                foreach ($values as $column => $value) {
                    $sheet .= '<c r="'.$this->columnName($column + 1).($index + 1).'" t="inlineStr"><is><t>'.htmlspecialchars((string) $value, ENT_XML1 | ENT_QUOTES, 'UTF-8').'</t></is></c>';
                }
                $sheet .= '</row>';
            }
            $zip->addFromString('xl/worksheets/sheet1.xml', $sheet.'</sheetData></worksheet>');
            $zip->close();
            $contents = file_get_contents($path);

            return ['filename' => 'catalogue-questions.xlsx', 'content_type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'contents' => $contents];
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    private function checkArchive(ZipArchive $zip): void
    {
        if ($zip->numFiles > 100) {
            $this->fail('The workbook contains too many archive entries.');
        }
        $total = 0;
        $names = [];
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $stat = $zip->statIndex($index);
            $name = $stat['name'];
            $total += $stat['size'];
            if (isset($names[$name]) || str_contains($name, '..') || str_contains($name, '\\')
                || str_starts_with($name, '/') || str_contains($name, "\0")
                || ($stat['encryption_method'] ?? 0) !== 0
                || $stat['size'] > self::MAX_ENTRY_BYTES || $total > self::MAX_EXPANDED_BYTES) {
                $this->fail('The workbook archive exceeds the safety limits or contains unsafe entries.');
            }
            $names[$name] = true;
            if (preg_match('~(?:vbaProject|xl/externalLinks/|xl/embeddings/)~i', $name)) {
                $this->fail('Remove macros, external links, and embedded objects before importing.');
            }
            if (str_ends_with($name, '.xml') || str_ends_with($name, '.rels')) {
                $xml = $this->entry($zip, $name);
                if (preg_match('/<!DOCTYPE|<!ENTITY/i', $xml)) {
                    $this->fail('XML document types and entities are not supported in import workbooks.');
                }
                if (str_ends_with($name, '.rels')) {
                    foreach ($this->xml($xml)->getElementsByTagNameNS(self::REL_NS, 'Relationship') as $relationship) {
                        if (strcasecmp($relationship->getAttribute('TargetMode'), 'External') === 0) {
                            $this->fail('Remove external relationships, including hyperlinks, before importing.');
                        }
                    }
                }
            }
        }
    }

    private function entry(ZipArchive $zip, string $name): string
    {
        $value = $zip->getFromName($name, self::MAX_ENTRY_BYTES + 1);
        if (! is_string($value) || strlen($value) > self::MAX_ENTRY_BYTES) {
            $this->fail('The workbook is missing a required file or exceeds the expanded size limit.');
        }

        return $value;
    }

    private function xml(string $contents): DOMDocument
    {
        if (! mb_check_encoding($contents, 'UTF-8') || str_contains($contents, "\0")) {
            $this->fail('The workbook XML must use UTF-8 encoding without null bytes.');
        }
        if (preg_match('/<!DOCTYPE|<!ENTITY/i', $contents)) {
            $this->fail('XML document types and entities are not supported in import workbooks.');
        }
        $previous = libxml_use_internal_errors(true);
        try {
            $document = new DOMDocument;
            $document->resolveExternals = false;
            $document->substituteEntities = false;
            if (! $document->loadXML($contents, LIBXML_NONET | LIBXML_COMPACT)) {
                $this->fail('The workbook contains invalid XML.');
            }

            return $document;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    private function xpath(DOMDocument $document): DOMXPath
    {
        $path = new DOMXPath($document);
        $path->registerNamespace('s', self::MAIN_NS);

        return $path;
    }

    private function richText(DOMXPath $path, DOMElement $element): string
    {
        $value = '';
        foreach ($path->query('./s:t|./s:r/s:t', $element) as $text) {
            $value .= $text->textContent;
        }

        return $value;
    }

    private function worksheet(DOMDocument $document, array $shared, int $maxRows): array
    {
        $path = $this->xpath($document);
        if ($path->query('//s:f')->length !== 0) {
            $this->fail('Formulas are not imported. Replace formulas with their values before uploading.');
        }
        $sourceRows = $path->query('/s:worksheet/s:sheetData/s:row');
        if ($sourceRows->length > 1001) {
            $this->fail('The worksheet exceeds the row limit.');
        }
        $headers = null;
        $rows = [];
        $seenRows = [];
        foreach ($sourceRows as $sourceRow) {
            $rowNumber = $sourceRow->getAttribute('r');
            if (! ctype_digit($rowNumber) || (int) $rowNumber < 1 || (int) $rowNumber > 1001 || isset($seenRows[$rowNumber])) {
                $this->fail('Use consecutive worksheet rows starting at row 1.');
            }
            $seenRows[$rowNumber] = true;
            $values = [];
            foreach ($path->query('./s:c', $sourceRow) as $cell) {
                if (! preg_match('/\A([A-Z]{1,2})([1-9][0-9]{0,3})\z/', $cell->getAttribute('r'), $reference)
                    || (int) $reference[2] !== (int) $rowNumber) {
                    $this->fail('The worksheet contains an invalid cell reference.');
                }
                $column = 0;
                foreach (str_split($reference[1]) as $letter) {
                    $column = $column * 26 + ord($letter) - ord('A') + 1;
                }
                if ($column > count(FileQuestionSchema::FIELDS) || array_key_exists($column - 1, $values)) {
                    $this->fail('Use only the documented question columns, with no duplicate cells.');
                }
                $type = $cell->getAttribute('t');
                $value = $path->query('./s:v', $cell)->item(0)?->textContent ?? '';
                if ($type === 's') {
                    if (! ctype_digit($value) || ! array_key_exists((int) $value, $shared)) {
                        $this->fail('The workbook contains an invalid shared-string reference.');
                    }
                    $value = $shared[(int) $value];
                } elseif ($type === 'inlineStr') {
                    $inline = $path->query('./s:is', $cell)->item(0);
                    $value = $inline instanceof DOMElement ? $this->richText($path, $inline) : '';
                } elseif (! in_array($type, ['', 'n', 'str', 'd', 'b'], true)) {
                    $this->fail('The worksheet contains an unsupported cell value.');
                }
                $values[$column - 1] = $value;
            }
            if (array_filter($values, fn (string $value): bool => trim($value) !== '') === []) {
                continue;
            }
            if ($headers === null) {
                if ((int) $rowNumber !== 1) {
                    $this->fail('Put the question column headers in the first worksheet row.');
                }
                $width = max(array_keys($values)) + 1;
                $headers = FileQuestionSchema::headers(array_replace(array_fill(0, $width, ''), $values));

                continue;
            }
            if (max(array_keys($values)) >= count($headers)) {
                $this->fail('A worksheet value lies outside the header columns.');
            }
            if (count($rows) >= $maxRows) {
                $this->fail('The file exceeds the configured question limit of '.$maxRows.'.');
            }
            $rows[] = array_combine($headers, array_replace(array_fill(0, count($headers), ''), $values));
        }
        if ($rows === []) {
            $this->fail('The workbook contains no question rows.');
        }

        return $rows;
    }

    private function columnName(int $number): string
    {
        $name = '';
        while ($number > 0) {
            $number--;
            $name = chr(ord('A') + $number % 26).$name;
            $number = intdiv($number, 26);
        }

        return $name;
    }
}
