<?php

namespace Nevela\Laravel\Assistant;

use RuntimeException;
use Smalot\PdfParser\Parser;
use Throwable;
use XMLReader;
use ZipArchive;

/**
 * A file's text, for the assistant: what goes with a message, or into the knowledge base.
 * Text kinds as they are, a spreadsheet (.xlsx) as CSV a sheet at a time, a PDF as the words
 * on its pages. Nothing is kept: the app shows the text, and the person sends it on.
 *
 * A refusal is a FileTextRefused, whose message is for the person.
 */
final class FileText
{
    /** Read as they are. */
    public const TEXTS = ['txt', 'md', 'markdown', 'csv', 'tsv', 'json', 'log', 'yaml', 'yml', 'html', 'xml'];

    /** The largest file taken, in bytes. */
    public const MAX_BYTES = 10 * 1024 * 1024;

    /** The most text one file gives: the knowledge base's own limit (Knowledge::MAX_CHARACTERS). */
    public const MAX_CHARACTERS = Knowledge::MAX_CHARACTERS;

    /** A spreadsheet, unpacked: more than this is not a spreadsheet anyone types. */
    private const MAX_UNZIPPED = 60 * 1024 * 1024;

    private const MAX_ROWS = 20000;

    /** What the picker offers, in one place for the apps' "PDF, Excel, CSV and text" line. */
    public const KINDS = 'PDF, Excel (.xlsx), CSV and text';

    /** @return string The file's text, never empty. */
    public static function read(string $path, string $name): string
    {
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $text = match (true) {
            in_array($extension, self::TEXTS, true) => self::plain($path, $name),
            $extension === 'xlsx' => self::spreadsheet($path, $name),
            $extension === 'pdf' => self::pdf($path, $name),
            in_array($extension, ['xls', 'ods', 'numbers'], true) => throw new FileTextRefused("{$name} is an older or other kind of spreadsheet. Save it as .xlsx or CSV."),
            in_array($extension, ['docx', 'doc', 'odt', 'pages', 'rtf'], true) => throw new FileTextRefused("{$name} is a word-processor file. Save it as PDF, or paste its text."),
            default => throw new FileTextRefused("{$name} isn't a kind this reads (".self::KINDS.').'),
        };
        $text = trim($text);
        if ($text === '') {
            throw new FileTextRefused($extension === 'pdf'
                ? "{$name} has no text to read: it may be scanned pictures of pages. Paste its text instead."
                : "{$name} is empty.");
        }
        if (mb_strlen($text) > self::MAX_CHARACTERS) {
            throw new FileTextRefused("{$name} is too long: more than ".number_format(self::MAX_CHARACTERS).' characters of text. Split it, or use a shorter part.');
        }

        return $text;
    }

    private static function plain(string $path, string $name): string
    {
        $text = (string) file_get_contents($path);
        // A file saved by Excel or Notepad may start with a byte-order mark, or not be UTF-8 at all.
        $text = preg_replace('/^\xEF\xBB\xBF/', '', $text) ?? $text;
        if (! mb_check_encoding($text, 'UTF-8')) {
            $converted = @mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
            if (! is_string($converted) || ! mb_check_encoding($converted, 'UTF-8')) {
                throw new FileTextRefused("{$name} isn't text this can read. Save it as UTF-8.");
            }
            $text = $converted;
        }

        return str_replace("\r\n", "\n", $text);
    }

    /**
     * Each sheet as CSV under its name. An .xlsx is a zip of XML: the shared strings, the
     * workbook's list of sheets, and a file a sheet. Read here rather than with a library,
     * for the little a CSV needs: values, not formulas or formatting. A date is the number
     * Excel keeps for it.
     */
    private static function spreadsheet(string $path, string $name): string
    {
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new FileTextRefused("{$name} isn't a spreadsheet this can open. Save it again as .xlsx, or as CSV.");
        }
        try {
            $unzipped = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $unzipped += (int) ($zip->statIndex($i)['size'] ?? 0);
            }
            if ($unzipped > self::MAX_UNZIPPED) {
                throw new FileTextRefused("{$name} is too large to read. Save the part you need as CSV.");
            }

            $strings = [];
            $shared = $zip->getFromName('xl/sharedStrings.xml');
            if (is_string($shared)) {
                self::each($shared, 'si', function (XMLReader $reader) use (&$strings) {
                    $strings[] = self::texts((string) $reader->readOuterXml());
                });
            }

            $targets = [];
            $relations = $zip->getFromName('xl/_rels/workbook.xml.rels');
            if (is_string($relations)) {
                self::each($relations, 'Relationship', function (XMLReader $reader) use (&$targets) {
                    $targets[(string) $reader->getAttribute('Id')] = (string) $reader->getAttribute('Target');
                });
            }
            $sheets = [];
            $workbook = $zip->getFromName('xl/workbook.xml');
            if (! is_string($workbook)) {
                throw new FileTextRefused("{$name} isn't a spreadsheet this can open. Save it again as .xlsx, or as CSV.");
            }
            self::each($workbook, 'sheet', function (XMLReader $reader) use (&$sheets, $targets) {
                $id = (string) $reader->getAttributeNs('id', 'http://schemas.openxmlformats.org/officeDocument/2006/relationships');
                $target = $targets[$id] ?? null;
                if ($target !== null) {
                    $target = ltrim($target, '/');
                    $sheets[(string) $reader->getAttribute('name')] = str_starts_with($target, 'xl/') ? $target : 'xl/'.$target;
                }
            });

            $out = [];
            $rows = 0;
            foreach ($sheets as $sheet => $file) {
                $xml = $zip->getFromName($file);
                if (! is_string($xml)) {
                    continue;
                }
                $lines = [];
                self::each($xml, 'row', function (XMLReader $reader) use (&$lines, &$rows, $strings, $name) {
                    if (++$rows > self::MAX_ROWS) {
                        throw new FileTextRefused("{$name} has more than ".number_format(self::MAX_ROWS)." rows. For that many, the resource's own import checks every row before writing any.");
                    }
                    $lines[] = self::csv(self::row((string) $reader->readOuterXml(), $strings));
                });
                // Trailing empty rows a sheet keeps for its formatting say nothing.
                while ($lines !== [] && trim(end($lines), ',') === '') {
                    array_pop($lines);
                }
                if ($lines !== []) {
                    $out[] = (count($sheets) > 1 ? "Sheet: {$sheet}\n" : '').implode("\n", $lines);
                }
            }

            return implode("\n\n", $out);
        } finally {
            $zip->close();
        }
    }

    /** Calls $each at every element named $element, reading the XML without loading entities or the network. */
    private static function each(string $xml, string $element, callable $each): void
    {
        $reader = XMLReader::XML($xml, null, LIBXML_NONET | LIBXML_COMPACT);
        if (! $reader instanceof XMLReader) {
            throw new RuntimeException('Unreadable XML.');
        }
        try {
            while (@$reader->read()) {
                if ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === $element) {
                    $each($reader);
                }
            }
        } finally {
            $reader->close();
        }
    }

    /** Every <t> inside a piece of XML, joined: a shared string or an inline one in runs. */
    private static function texts(string $xml): string
    {
        $text = '';
        self::each($xml, 't', function (XMLReader $reader) use (&$text) {
            $text .= $reader->readString();
        });

        return $text;
    }

    /**
     * One <row>'s values, in their columns: a cell left empty in the sheet is missing from
     * the XML, and its place is kept.
     *
     * @param  list<string>  $strings
     * @return list<string>
     */
    private static function row(string $xml, array $strings): array
    {
        $values = [];
        $next = 0;
        self::each($xml, 'c', function (XMLReader $reader) use (&$values, &$next, $strings) {
            $reference = (string) $reader->getAttribute('r');
            $column = preg_match('/^([A-Z]+)/', $reference, $letters) === 1 ? self::column($letters[1]) : $next;
            $type = (string) $reader->getAttribute('t');
            $cell = (string) $reader->readOuterXml();
            $raw = preg_match('#<(?:\w+:)?v>(.*?)</(?:\w+:)?v>#s', $cell, $found) === 1 ? html_entity_decode($found[1], ENT_QUOTES | ENT_XML1, 'UTF-8') : '';
            $value = match ($type) {
                's' => $strings[(int) $raw] ?? '',
                'inlineStr' => self::texts($cell),
                'b' => $raw === '1' ? 'TRUE' : 'FALSE',
                default => $raw,
            };
            $values[$column] = $value;
            $next = $column + 1;
        });
        $row = [];
        for ($at = 0, $last = $values === [] ? -1 : max(array_keys($values)); $at <= $last; $at++) {
            $row[] = $values[$at] ?? '';
        }

        return $row;
    }

    /** "A" is 0, "Z" 25, "AA" 26. */
    private static function column(string $letters): int
    {
        $number = 0;
        foreach (str_split($letters) as $letter) {
            $number = $number * 26 + (ord($letter) - 64);
        }

        return $number - 1;
    }

    /** @param list<string> $values */
    private static function csv(array $values): string
    {
        return implode(',', array_map(
            fn (string $value) => preg_match('/[",\n\r]/', $value) === 1 ? '"'.str_replace('"', '""', $value).'"' : $value,
            $values,
        ));
    }

    private static function pdf(string $path, string $name): string
    {
        try {
            $document = (new Parser)->parseFile($path);
            $pages = [];
            foreach ($document->getPages() as $page) {
                $text = trim(preg_replace("/[ \t]+/", ' ', $page->getText()) ?? '');
                if ($text !== '') {
                    $pages[] = $text;
                }
            }

            return implode("\n\n", $pages);
        } catch (FileTextRefused $refused) {
            throw $refused;
        } catch (Throwable) {
            throw new FileTextRefused("{$name} couldn't be read as a PDF. If it opens on your computer, paste its text instead.");
        }
    }
}
