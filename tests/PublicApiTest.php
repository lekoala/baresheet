<?php

declare(strict_types=1);

namespace LeKoala\Baresheet\Tests;

use Generator;
use LeKoala\Baresheet\Baresheet;
use LeKoala\Baresheet\ReaderInterface;
use LeKoala\Baresheet\WriterInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use ReflectionParameter;

class PublicApiTest extends TestCase
{
    /** @param list<string> $parameters */
    #[DataProvider('entryPoints')]
    public function testEntryPointSignature(string $class, string $method, array $parameters, string $returnType): void
    {
        $reflection = new ReflectionMethod($class, $method);
        self::assertTrue($reflection->isPublic());
        self::assertSame($class === Baresheet::class, $reflection->isStatic());
        self::assertSame($returnType, (string) $reflection->getReturnType());
        self::assertSame(
            $parameters,
            array_map(
                static fn(ReflectionParameter $parameter): string => $parameter->getName(),
                $reflection->getParameters(),
            ),
        );
    }

    public static function entryPoints(): array
    {
        return [
            'facade read' => [Baresheet::class, 'read', ['filename', 'options'], Generator::class],
            'facade readString' => [Baresheet::class, 'readString', ['contents', 'ext', 'options'], Generator::class],
            'facade write' => [Baresheet::class, 'write', ['data', 'filename', 'options'], 'bool'],
            'facade writeStream' => [Baresheet::class, 'writeStream', ['data', 'ext', 'options'], ''],
            'facade writeString' => [Baresheet::class, 'writeString', ['data', 'ext', 'options'], 'string'],
            'facade output' => [Baresheet::class, 'output', ['data', 'filename', 'options'], 'void'],
            'facade getReader' => [Baresheet::class, 'getReader', ['ext'], ReaderInterface::class],
            'facade getWriter' => [Baresheet::class, 'getWriter', ['ext'], WriterInterface::class],
            'reader readFile' => [ReaderInterface::class, 'readFile', ['filename'], Generator::class],
            'reader readString' => [ReaderInterface::class, 'readString', ['contents'], Generator::class],
            'writer writeFile' => [WriterInterface::class, 'writeFile', ['data', 'filename'], 'bool'],
            'writer writeString' => [WriterInterface::class, 'writeString', ['data'], 'string'],
            'writer writeStream' => [WriterInterface::class, 'writeStream', ['data'], ''],
            'writer output' => [WriterInterface::class, 'output', ['data', 'filename'], 'void'],
            'writer outputStream' => [WriterInterface::class, 'outputStream', ['data', 'filename'], 'void'],
        ];
    }
}
