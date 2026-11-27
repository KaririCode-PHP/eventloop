<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Tests\Conformance;

use PHPUnit\Framework\TestCase;

/**
 * Spec V4.0: exceptions are raised through semantic factories only.
 */
final class ExceptionFactoryConformanceTest extends TestCase
{
    public function testNoExceptionIsConstructedOutsideTheExceptionFactories(): void
    {
        $offenders = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(__DIR__ . '/../../src', \FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file) {
            if ($file->getExtension() !== 'php' || str_contains($file->getPathname(), '/Exception/')) {
                continue;
            }

            foreach (file($file->getPathname()) ?: [] as $number => $line) {
                if (preg_match('/new\s+\\\\?[\w\\\\]*Exception\s*\(/', $line) === 1) {
                    $offenders[] = basename($file->getPathname()) . ':' . ($number + 1);
                }
            }
        }

        self::assertSame([], $offenders);
    }
}
