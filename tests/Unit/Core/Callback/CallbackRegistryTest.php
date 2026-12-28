<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Tests\Unit\Core\Callback;

use KaririCode\EventLoop\Core\Callback\CallbackEntry;
use KaririCode\EventLoop\Core\Callback\CallbackRegistry;
use KaririCode\EventLoop\Core\Callback\CallbackType;
use KaririCode\EventLoop\Exception\UnknownCallbackException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(CallbackRegistry::class)]
#[CoversClass(CallbackEntry::class)]
#[CoversClass(CallbackType::class)]
#[CoversClass(UnknownCallbackException::class)]
final class CallbackRegistryTest extends TestCase
{
    #[Test]
    public function idsNameTheTypeAndNeverRepeat(): void
    {
        $registry = new CallbackRegistry();
        $callback = static fn(): null => null;

        $delay = $registry->register(CallbackType::Delay, $callback);
        $signal = $registry->register(CallbackType::Signal, $callback);

        self::assertSame(['delay_1', 'signal_2'], [$delay->id, $signal->id]);
        self::assertSame(CallbackType::Signal, $signal->type);
        self::assertSame($callback, $delay->callback);
        self::assertSame($signal, $registry->get('signal_2'));
        self::assertCount(2, $registry);
    }

    #[Test]
    public function aNewEntryIsEnabledReferencedAndKeepsTheLoopAlive(): void
    {
        $registry = new CallbackRegistry();
        self::assertFalse($registry->hasActiveWork());

        $entry = $registry->register(CallbackType::Repeat, static fn(): null => null);

        self::assertTrue($entry->enabled);
        self::assertTrue($entry->referenced);
        self::assertTrue($entry->isActive());
        self::assertTrue($registry->hasActiveWork());
    }

    #[Test]
    public function onlyEnabledReferencedEntriesKeepTheLoopAlive(): void
    {
        $registry = new CallbackRegistry();
        $a = $registry->register(CallbackType::Repeat, static fn(): null => null);
        $b = $registry->register(CallbackType::Defer, static fn(): null => null);

        $registry->unreference($a->id);
        self::assertTrue($registry->hasActiveWork(), 'b still counts');
        self::assertFalse($a->isActive());

        $registry->disable($b->id);
        self::assertFalse($registry->hasActiveWork());
        self::assertFalse($b->enabled);

        $registry->disable($a->id); // already inactive: the count does not go below zero
        $registry->reference($a->id);
        self::assertFalse($registry->hasActiveWork(), 'a is referenced again but disabled');

        $registry->enable($a->id);
        self::assertTrue($registry->hasActiveWork());

        $registry->enable($a->id); // twice changes nothing
        $registry->remove($a->id);
        self::assertFalse($registry->hasActiveWork(), 'counted once, removed once');
    }

    #[Test]
    public function removingAnInactiveEntryLeavesTheCountAlone(): void
    {
        $registry = new CallbackRegistry();
        $inactive = $registry->register(CallbackType::Delay, static fn(): null => null);
        $other = $registry->register(CallbackType::Delay, static fn(): null => null);
        $registry->disable($inactive->id);

        $registry->remove($inactive->id);
        $registry->remove($inactive->id);
        $registry->remove('delay_99');

        self::assertTrue($registry->hasActiveWork(), 'the other entry still counts');
        self::assertFalse($registry->has($inactive->id));
        self::assertCount(1, $registry);

        $registry->disable($other->id);
        self::assertFalse($registry->hasActiveWork(), 'and it was the only one counted');
    }

    #[Group('fail-closed')]
    #[Test]
    public function anUnknownIdIsReportedByEveryOperationButRemove(): void
    {
        $registry = new CallbackRegistry();

        foreach (['get', 'enable', 'disable', 'reference', 'unreference'] as $operation) {
            try {
                $registry->{$operation}('defer_7');
                self::fail($operation . ' reports an unknown id');
            } catch (UnknownCallbackException $e) {
                self::assertSame(2050, $e->getCode());
                self::assertSame('[EL_2050] No callback is registered under that id.', $e->getMessage());
                self::assertSame('defer_7', $e->callbackId);
            }
        }
    }

    #[Test]
    public function theTypeValuePrefixesTheId(): void
    {
        self::assertSame(
            ['defer', 'delay', 'repeat', 'readable', 'writable', 'signal'],
            array_map(static fn(CallbackType $type): string => $type->value, CallbackType::cases()),
        );
    }
}
