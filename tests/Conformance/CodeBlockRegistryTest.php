<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Tests\Conformance;

use KaririCode\EventLoop\Exception\EventLoopCode;
use KaririCode\Exception\ErrorCodeTable;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * EventLoopCode against the ecosystem registry of record, CODE-BLOCKS.md of
 * kariricode/exception, read from the installed package (ADR-008).
 */
#[CoversNothing]
final class CodeBlockRegistryTest extends TestCase
{
    private const string REGISTRY = __DIR__ . '/../../vendor/kariricode/exception/CODE-BLOCKS.md';

    #[Test]
    public function eventLoopCodeIsAValidCodeTable(): void
    {
        $table = new ErrorCodeTable(EventLoopCode::class);

        self::assertSame('EL', $table->prefix);
        self::assertSame([2000, 2499], [$table->block->first, $table->block->last]);
    }

    #[Test]
    public function theRegistryGivesThisPackageItsBlockAndPrefix(): void
    {
        $rows = array_values(array_filter(
            file(self::REGISTRY, FILE_IGNORE_NEW_LINES) ?: [],
            static fn(string $line): bool => str_contains($line, '| kariricode/eventloop |'),
        ));

        self::assertCount(1, $rows, 'one block for kariricode/eventloop');
        self::assertMatchesRegularExpression('/\A\| 2000–2499 \| EL \| kariricode\/eventloop \| (released|claimed) \|/u', $rows[0]);
    }

    #[Test]
    public function codesFollowTheDocumentedLayout(): void
    {
        $ranges = [
            'the loop and fiber suspensions' => [2000, 2049],
            'callback ids' => [2050, 2099],
            'timers' => [2100, 2199],
            'streams' => [2200, 2299],
            'signals' => [2300, 2399],
            'cancellation' => [2400, 2499],
        ];

        foreach (EventLoopCode::cases() as $case) {
            $inRange = array_filter($ranges, static fn(array $range): bool => $case->value >= $range[0] && $case->value <= $range[1]);
            self::assertCount(1, $inRange, $case->name . ' sits in a documented range');
        }
    }
}
