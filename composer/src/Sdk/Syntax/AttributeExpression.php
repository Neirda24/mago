<?php

declare(strict_types=1);

namespace Mago\Sdk\Syntax;

use Mago\Sdk\Exception\InvalidArgumentException;
use Mago\Sdk\Internal\Syntax\NodeReader;

/**
 * A structured view over a single attribute.
 *
 * @api
 * @mago-expect lint:cyclomatic-complexity
 */
final class AttributeExpression
{
    /** @var list<CallArgument> */
    public readonly array $arguments;

    /**
     * @param list<CallArgument> $arguments
     */
    private function __construct(
        public readonly Node $node,
        public readonly Node $name,
        public readonly ?Node $argumentList,
        array $arguments,
    ) {
        $this->arguments = $arguments;
    }

    public static function fromNode(SourceFile $source, Node $node): self
    {
        if ($node->kind !== NodeKind::Attribute) {
            throw new InvalidArgumentException('An attribute view requires an attribute node.');
        }

        $children = $source->getChildren($node);
        $name = $children[0] ?? throw new InvalidArgumentException('An attribute node has no name.');
        $argumentList = $children[1] ?? null;
        if ($argumentList !== null && $argumentList->kind !== NodeKind::PartialArgumentList) {
            throw new InvalidArgumentException('An attribute node has an unexpected argument list.');
        }

        return new self(
            $node,
            $name,
            $argumentList,
            $argumentList === null ? [] : NodeReader::readArgumentList($source, $argumentList),
        );
    }

    /**
     * Every attribute of one `#[...]` group, in source order.
     *
     * @return list<self>
     */
    public static function fromList(SourceFile $source, Node $node): array
    {
        if ($node->kind !== NodeKind::AttributeList) {
            throw new InvalidArgumentException('An attribute-list view requires an attribute-list node.');
        }

        $attributes = [];
        foreach ($source->getChildren($node) as $attribute) {
            $attributes[] = self::fromNode($source, $attribute);
        }

        return $attributes;
    }

    /** The name as written: unqualified, qualified, or fully qualified. */
    public function getName(SourceFile $source): string
    {
        return $source->getText($this->name);
    }

    /** The name as resolved against the file's `use` statements and namespace. */
    public function getResolvedName(SourceFile $source): ?ResolvedName
    {
        return $source->getResolvedName($this->name);
    }

    /** Whether parentheses follow the name: `#[Foo()]` has an argument list, `#[Foo]` none. */
    public function hasArgumentList(): bool
    {
        return $this->argumentList !== null;
    }

    /** The unnamed argument at `$index`, else the first named argument called one of `$names`. */
    public function getArgument(int $index, string ...$names): ?CallArgument
    {
        return NodeReader::selectArgument($this->arguments, $index, ...$names);
    }
}
