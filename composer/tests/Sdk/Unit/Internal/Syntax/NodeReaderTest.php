<?php

declare(strict_types=1);

namespace Mago\Tests\Sdk\Unit\Internal\Syntax;

use Mago\Sdk\Internal\Syntax\NodeReader;
use Mago\Sdk\Span;
use Mago\Sdk\Syntax\CallArgument;
use Mago\Sdk\Syntax\Node;
use Mago\Sdk\Syntax\NodeKind;
use PHPUnit\Framework\TestCase;

final class NodeReaderTest extends TestCase
{
    public function testTheUnnamedArgumentAtTheIndexWinsOverANamedOne(): void
    {
        $positional = self::argument(0, null);
        $named = self::argument(1, 'subject');

        self::assertSame($positional, NodeReader::selectArgument([$positional, $named], 0, 'subject'));
        self::assertSame($named, NodeReader::selectArgument([$positional, $named], 1, 'subject'));
    }

    public function testANamedArgumentAtTheIndexIsNotReturnedForIt(): void
    {
        self::assertNull(NodeReader::selectArgument([self::argument(0, null), self::argument(1, 'subject')], 1));
    }

    public function testTheFirstArgumentCalledOneOfTheNamesWins(): void
    {
        $target = self::argument(0, 'target');
        $subject = self::argument(1, 'subject');

        self::assertSame($target, NodeReader::selectArgument([$target, $subject], 2, 'subject', 'target'));
    }

    public function testNamesAreComparedAsWritten(): void
    {
        self::assertNull(NodeReader::selectArgument([self::argument(0, 'Subject')], 1, 'subject'));
    }

    public function testAnIndexWithoutAnArgumentSelectsNothing(): void
    {
        $arguments = [self::argument(0, null)];

        self::assertNull(NodeReader::selectArgument($arguments, -1));
        self::assertNull(NodeReader::selectArgument($arguments, 1));
    }

    /**
     * @param non-negative-int $index
     */
    private static function argument(int $index, ?string $name): CallArgument
    {
        $node = new Node($index, NodeKind::Argument, new Span($index, $index + 1), null);

        return new CallArgument($index, $node, $node, $name, false);
    }
}
