<?php

namespace Tests\Unit;

use App\Exceptions\CsvColumnMismatchException;
use App\File\Csv;
use PHPUnit\Framework\TestCase;

class CsvTest extends TestCase {
    private function parse(string $content, bool $hasHeaderRow = true, string $delimiter = ',', string $encoding = 'UTF-8'): array {
        $handle = fopen('php://memory', 'r+');
        fwrite($handle, $content);
        rewind($handle);

        $csv = new Csv($hasHeaderRow, $delimiter, $encoding);
        $headers = $csv->parseHeaders($handle);
        $rows = [];
        $csv->parse($handle, function ($row) use (&$rows) {
            $rows[] = $row;
        });
        fclose($handle);

        return ['headers' => $headers, 'rows' => $rows, 'dataRows' => $csv->getDataRows()];
    }

    public function testQuotedValueWithLineBreaks() {
        $result = $this->parse("name,text,parent\nA,\"first line\nsecond line\r\nthird line\",P\nB,single,P\n");

        $this->assertEquals(['name', 'text', 'parent'], $result['headers']);
        $this->assertEquals([
            ['name' => 'A', 'text' => "first line\nsecond line\r\nthird line", 'parent' => 'P'],
            ['name' => 'B', 'text' => 'single', 'parent' => 'P'],
        ], $result['rows']);
        $this->assertEquals(2, $result['dataRows']);
    }

    public function testVerticalTabBecomesLineBreak() {
        $result = $this->parse("name,text\nA,first\vsecond\n");

        $this->assertEquals("first\nsecond", $result['rows'][0]['text']);
    }

    public function testDoubledQuotesAndBackslashes() {
        $result = $this->parse("name,text\nA,\"say \"\"hi\"\" to C:\\dir\\\"\nB,“curly” quotes\n");

        $this->assertEquals('say "hi" to C:\\dir\\', $result['rows'][0]['text']);
        $this->assertEquals('“curly” quotes', $result['rows'][1]['text']);
    }

    public function testLineBreakInFirstRowWithoutHeaderRow() {
        $result = $this->parse("A;\"x\ny\";P\n", false, ';');

        $this->assertEquals(['#1', '#2', '#3'], $result['headers']);
        $this->assertEquals([['#1' => 'A', '#2' => "x\ny", '#3' => 'P']], $result['rows']);
        // Without header row every record is data
        $this->assertEquals(1, $result['dataRows']);
    }

    public function testEmptyLinesAreSkipped() {
        $result = $this->parse("name,text\n\nA,a\n\n\nB,b\n");

        $this->assertEquals(['A', 'B'], array_column($result['rows'], 'name'));
        $this->assertEquals(2, $result['dataRows']);
    }

    public function testConvertsEncoding() {
        $result = $this->parse(mb_convert_encoding("name,text\nFläche,\"Größe\nä\"\n", 'ISO-8859-1', 'UTF-8'), encoding: 'ISO-8859-1');

        $this->assertEquals('Fläche', $result['rows'][0]['name']);
        $this->assertEquals("Größe\nä", $result['rows'][0]['text']);
    }

    public function testColumnMismatch() {
        $this->expectException(CsvColumnMismatchException::class);
        $this->parse("name,text\nA,a,extra\n");
    }

    public function testByteOrderMarkIsSkipped() {
        $result = $this->parse("\xEF\xBB\xBF\"name\",text\nA,a\n");

        $this->assertEquals(['name', 'text'], $result['headers']);
        $this->assertEquals([['name' => 'A', 'text' => 'a']], $result['rows']);
    }

    public function testWindowsLineEndingsAndNoTrailingNewline() {
        $result = $this->parse("name,text\r\nA,a\r\nB,b");

        $this->assertEquals(['name', 'text'], $result['headers']);
        $this->assertEquals([
            ['name' => 'A', 'text' => 'a'],
            ['name' => 'B', 'text' => 'b'],
        ], $result['rows']);
    }

    public function testQuotedDelimiterAndTabDelimiter() {
        $result = $this->parse("name\ttext\nA\t\"a\tb, c\"\n", delimiter: "\t");

        $this->assertEquals([['name' => 'A', 'text' => "a\tb, c"]], $result['rows']);
    }

    public function testValuesAreTrimmed() {
        $result = $this->parse(" name , text \n  A  ,\"  a  \"\n");

        $this->assertEquals([['name' => 'A', 'text' => 'a']], $result['rows']);
    }

    public function testEmptyFile() {
        $this->expectException(\Exception::class);
        $this->parse('');
    }
}
