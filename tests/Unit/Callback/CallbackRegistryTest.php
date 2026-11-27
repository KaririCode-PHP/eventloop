<?php

declare(strict_types=1);

namespace KaririCode\EventLoop\Tests\Unit\Callback;

use KaririCode\EventLoop\Callback\CallbackEntry;
use KaririCode\EventLoop\Callback\CallbackRegistry;
use KaririCode\EventLoop\Callback\CallbackType;
use KaririCode\EventLoop\Exception\InvalidCallbackException;
use PHPUnit\Framework\TestCase;

final class CallbackRegistryTest extends TestCase
{
    private CallbackRegistry $registry;

    protected function setUp(): void
    {
        $this->registry = new CallbackRegistry();
    }

    public function testRegisterReturnsEntryWithUniqueId(): void
    {
        $entry1 = $this->registry->register(CallbackType::Delay, fn() => null);
        $entry2 = $this->registry->register(CallbackType::Delay, fn() => null);

        $this->assertInstanceOf(CallbackEntry::class, $entry1);
        $this->assertNotSame($entry1->id, $entry2->id);
        $this->assertStringStartsWith('delay_', $entry1->id);
    }

    public function testIdPrefixMatchesType(): void
    {
        // Enum cases cannot be array keys — use explicit [type, prefix] pairs.
        $cases = [
            [CallbackType::Defer, 'defer_'],
            [CallbackType::Delay, 'delay_'],
            [CallbackType::Repeat, 'repeat_'],
            [CallbackType::Readable, 'readable_'],
            [CallbackType::Writable, 'writable_'],
            [CallbackType::Signal, 'signal_'],
            [CallbackType::Microtask, 'microtask_'],
        ];

        foreach ($cases as [$type, $prefix]) {
            $entry = $this->registry->register($type, fn() => null);
            $this->assertStringStartsWith($prefix, $entry->id, "Type {$type->name} should prefix with {$prefix}");
        }
    }

    public function testCancelRemovesEntry(): void
    {
        $entry = $this->registry->register(CallbackType::Delay, fn() => null);
        $this->assertTrue($this->registry->has($entry->id));

        $this->registry->cancel($entry->id);
        $this->assertFalse($this->registry->has($entry->id));
    }

    public function testDisableAndEnable(): void
    {
        $entry = $this->registry->register(CallbackType::Delay, fn() => null);
        $this->assertTrue($this->registry->isEnabled($entry->id));

        $this->registry->disable($entry->id);
        $this->assertFalse($this->registry->isEnabled($entry->id));

        $this->registry->enable($entry->id);
        $this->assertTrue($this->registry->isEnabled($entry->id));
    }

    public function testReferenceAndUnreference(): void
    {
        $entry = $this->registry->register(CallbackType::Delay, fn() => null);
        $this->assertTrue($this->registry->isReferenced($entry->id));

        $this->registry->unreference($entry->id);
        $this->assertFalse($this->registry->isReferenced($entry->id));

        $this->registry->reference($entry->id);
        $this->assertTrue($this->registry->isReferenced($entry->id));
    }

    public function testHasActiveWorkRespectsReferenceAndEnabled(): void
    {
        $this->assertFalse($this->registry->hasActiveWork());

        $entry = $this->registry->register(CallbackType::Delay, fn() => null);
        $this->assertTrue($this->registry->hasActiveWork());

        // Unreferenced: not active work
        $this->registry->unreference($entry->id);
        $this->assertFalse($this->registry->hasActiveWork());

        // Re-referenced but disabled: not active work
        $this->registry->reference($entry->id);
        $this->registry->disable($entry->id);
        $this->assertFalse($this->registry->hasActiveWork());

        // Both enabled and referenced: active
        $this->registry->enable($entry->id);
        $this->assertTrue($this->registry->hasActiveWork());
    }

    public function testIdsByType(): void
    {
        $this->registry->register(CallbackType::Delay, fn() => null);
        $this->registry->register(CallbackType::Delay, fn() => null);
        $this->registry->register(CallbackType::Readable, fn() => null);

        $delayIds = $this->registry->idsByType(CallbackType::Delay);
        $readIds = $this->registry->idsByType(CallbackType::Readable);
        $signalIds = $this->registry->idsByType(CallbackType::Signal);

        $this->assertCount(2, $delayIds);
        $this->assertCount(1, $readIds);
        $this->assertCount(0, $signalIds);
    }

    public function testGetThrowsForUnknownId(): void
    {
        $this->expectException(InvalidCallbackException::class);
        $this->expectExceptionMessageMatches('/nonexistent/');

        $this->registry->get('nonexistent');
    }

    public function testDisableThrowsForUnknownId(): void
    {
        $this->expectException(InvalidCallbackException::class);
        $this->registry->disable('nonexistent');
    }

    public function testCount(): void
    {
        $this->assertSame(0, $this->registry->count());

        $e1 = $this->registry->register(CallbackType::Delay, fn() => null);
        $e2 = $this->registry->register(CallbackType::Readable, fn() => null);
        $this->assertSame(2, $this->registry->count());

        $this->registry->cancel($e1->id);
        $this->assertSame(1, $this->registry->count());
    }

    public function testAllReturnsAllEntries(): void
    {
        $e1 = $this->registry->register(CallbackType::Delay, fn() => null);
        $e2 = $this->registry->register(CallbackType::Signal, fn() => null);

        $all = $this->registry->callbacks;
        $this->assertCount(2, $all);
        $this->assertArrayHasKey($e1->id, $all);
        $this->assertArrayHasKey($e2->id, $all);
    }

    public function testEntryStoresCallbackAndValue(): void
    {
        $fn = fn() => 'hello';
        $entry = $this->registry->register(CallbackType::Delay, $fn, 'timer_42');

        $this->assertSame(CallbackType::Delay, $entry->type);
        $this->assertSame('timer_42', $entry->value);
    }
}
