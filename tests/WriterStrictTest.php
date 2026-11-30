<?php

declare(strict_types=1);

namespace LeKoala\Baresheet\Tests;

use LeKoala\Baresheet\CsvWriter;
use LeKoala\Baresheet\Exception\WriteException;
use LeKoala\Baresheet\OdsWriter;
use LeKoala\Baresheet\Options;
use LeKoala\Baresheet\WriterInterface;
use LeKoala\Baresheet\XlsxWriter;

class WriterStrictTest extends TestCase
{
    /** @return array<string, WriterInterface> */
    private static function writers(): array
    {
        return [
            'csv' => new CsvWriter(),
            'xlsx' => new XlsxWriter(),
            'ods' => new OdsWriter(),
        ];
    }

    public function testStrictRejectsRaggedPositionalRowsInEveryWriter(): void
    {
        foreach (self::writers() as $format => $writer) {
            $writer->strict = true;
            try {
                $writer->writeString([[1, 2], [1]]);
                self::fail($format . ' should reject a ragged row');
            } catch (WriteException $e) {
                self::assertStringContainsString('has 1 columns, expected 2', $e->getMessage(), $format);
            }
        }
    }

    public function testStrictRejectsMissingAndUnknownAssociativeKeysInEveryWriter(): void
    {
        foreach (self::writers() as $format => $writer) {
            $writer->strict = true;
            try {
                $writer->writeString([
                    ['id' => 1, 'name' => 'Alice'],
                    ['id' => 2],
                ]);
                self::fail($format . ' should reject a missing key');
            } catch (WriteException $e) {
                self::assertStringContainsString('missing columns: name', $e->getMessage(), $format);
            }

            try {
                $writer->writeString([
                    ['id' => 1, 'name' => 'Alice'],
                    ['id' => 2, 'name' => 'Bob', 'email' => 'bob@example.com'],
                ]);
                self::fail($format . ' should reject an unknown key');
            } catch (WriteException $e) {
                self::assertStringContainsString('unknown columns: email', $e->getMessage(), $format);
            }
        }
    }

    public function testStrictAcceptsReorderedAssociativeRowsInEveryWriter(): void
    {
        foreach (self::writers() as $writer) {
            $writer->strict = true;
            $result = $writer->writeString([
                ['id' => 1, 'name' => 'Alice'],
                ['name' => 'Bob', 'id' => 2],
            ]);
            self::assertNotSame('', $result);
        }
    }

    public function testStrictValidatesExplicitFlatSchemaByWidthOrKeys(): void
    {
        foreach (self::writers() as $format => $writer) {
            $writer->strict = true;
            $writer->headers = ['id', 'name'];
            $writer->writeString([[1, 'Alice']]);
            $writer->writeString([['name' => 'Alice', 'id' => 1]]);

            try {
                $writer->writeString([['id' => 1]]);
                self::fail($format . ' should reject a missing schema key');
            } catch (WriteException $e) {
                self::assertStringContainsString('missing columns: name', $e->getMessage(), $format);
            }
        }
    }

    public function testStrictValidatesHierarchicalTerminalPaths(): void
    {
        $headers = [
            'Identity' => ['id', 'name'],
            'Contact' => ['email', 'phone'],
        ];
        $validRow = [
            'Identity' => ['id' => 1, 'name' => 'Alice'],
            'Contact' => ['email' => 'alice@example.com', 'phone' => '123'],
        ];

        foreach (self::writers() as $format => $writer) {
            $writer->strict = true;
            $writer->headers = $headers;
            $writer->writeString([$validRow]);

            $invalidRow = $validRow;
            unset($invalidRow['Contact']['email']);
            try {
                $writer->writeString([$invalidRow]);
                self::fail($format . ' should reject a missing terminal path');
            } catch (WriteException $e) {
                self::assertStringContainsString('missing columns: Contact.email', $e->getMessage(), $format);
            }

            $unknownRow = $validRow;
            $unknownRow['Contact']['mobile'] = '456';
            try {
                $writer->writeString([$unknownRow]);
                self::fail($format . ' should reject an unknown terminal path');
            } catch (WriteException $e) {
                self::assertStringContainsString('unknown columns: Contact.mobile', $e->getMessage(), $format);
            }
        }
    }

    public function testOptionsApplyStrictToSpreadsheetWriters(): void
    {
        $options = new Options(strict: true);
        foreach ([new XlsxWriter($options), new OdsWriter($options)] as $writer) {
            try {
                $writer->writeString([[1, 2], [1]]);
                self::fail('strict option should be applied');
            } catch (WriteException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testStrictRejectsMixedPositionalAndAssociativeRows(): void
    {
        foreach (self::writers() as $format => $writer) {
            $writer->strict = true;
            try {
                $writer->writeString([['id' => 1, 'name' => 'Alice'], [2, 'Bob']]);
                self::fail($format . ' should reject a positional row after an associative row');
            } catch (WriteException $e) {
                self::assertStringContainsString('mixes positional and associative data', $e->getMessage(), $format);
            }

            try {
                $writer->writeString([[1, 'Alice'], ['id' => 2, 'name' => 'Bob']]);
                self::fail($format . ' should reject an associative row after a positional row');
            } catch (WriteException $e) {
                self::assertStringContainsString('mixes positional and associative data', $e->getMessage(), $format);
            }
        }
    }

    public function testGeneratorRowsAreAcceptedWithoutMaterialization(): void
    {
        foreach (self::writers() as $writer) {
            $rows = (static function (): \Generator {
                yield ['id' => 1, 'name' => 'Alice'];
                yield ['name' => 'Bob', 'id' => 2];
            })();
            self::assertNotSame('', $writer->writeString($rows));
        }
    }

    public function testStrictAcceptsNumericHeaderKeys(): void
    {
        foreach (self::writers() as $format => $writer) {
            $writer->strict = true;
            $writer->headers = [2026, 'name'];
            try {
                self::assertNotSame('', $writer->writeString([[2026 => 'x', 'name' => 'Alice']]));
            } catch (WriteException $e) {
                self::fail($format . ' rejected numeric header keys: ' . $e->getMessage());
            }
        }
    }

    public function testStrictAcceptsNestedNumericLeafKeys(): void
    {
        foreach (self::writers() as $format => $writer) {
            $writer->strict = true;
            $writer->headers = ['Metrics' => ['0', '1']];
            try {
                self::assertNotSame('', $writer->writeString([['Metrics' => ['a', 'b']]]));
            } catch (WriteException $e) {
                self::fail($format . ' rejected nested numeric leaf keys: ' . $e->getMessage());
            }
        }
    }

    public function testExplicitSchemaRejectsUnknownKeysEvenWhenNotStrict(): void
    {
        foreach (self::writers() as $format => $writer) {
            $writer->headers = ['id', 'name'];
            try {
                $writer->writeString([['id' => 1, 'name' => 'Alice', 'email' => 'alice@example.com']]);
                self::fail($format . ' should reject an unknown schema key');
            } catch (WriteException $e) {
                self::assertStringContainsString('unknown columns', $e->getMessage(), $format);
                self::assertStringContainsString('email', $e->getMessage(), $format);
            }

            self::assertNotSame('', $writer->writeString([['id' => 1]]));
        }
    }

    public function testStrictAcceptsMixedShapesWhenExplicitSchemaMatchesBoth(): void
    {
        foreach (self::writers() as $writer) {
            $writer->strict = true;
            $writer->headers = ['id', 'name'];
            self::assertNotSame('', $writer->writeString([
                [1, 'Alice'],
                ['name' => 'Bob', 'id' => 2],
            ]));
        }
    }

    public function testNullHierarchicalGroupsRemainPermissiveWhenNotStrict(): void
    {
        foreach (self::writers() as $format => $writer) {
            $writer->headers = ['User' => ['FirstName', 'LastName']];
            try {
                self::assertNotSame('', $writer->writeString([['User' => null]]));
            } catch (WriteException $e) {
                self::fail($format . ' rejected a null hierarchical group: ' . $e->getMessage());
            }
        }
    }

    public function testStrictRejectsUnknownEmptyHierarchicalGroups(): void
    {
        foreach (self::writers() as $format => $writer) {
            $writer->strict = true;
            $writer->headers = ['User' => ['FirstName', 'LastName']];
            try {
                $writer->writeString([[
                    'User' => ['FirstName' => 'Alice', 'LastName' => 'Doe'],
                    'Extra' => [],
                ]]);
                self::fail($format . ' should reject an unknown empty group');
            } catch (WriteException $e) {
                self::assertStringContainsString('unknown columns: Extra', $e->getMessage(), $format);
            }
        }
    }
}
