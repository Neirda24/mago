<?php

declare(strict_types=1);

namespace Mago\Sdk\Internal\Syntax;

use Mago\Sdk\Syntax\CallArgument;
use Mago\Sdk\Syntax\Node;
use Mago\Sdk\Syntax\NodeKind;
use Mago\Sdk\Syntax\SourceFile;

use function in_array;
use function str_starts_with;

/**
 * Low-level reads shared by the structured views in `Mago\Sdk\Syntax`.
 *
 * @internal
 * @mago-expect lint:cyclomatic-complexity
 */
final class NodeReader
{
    /**
     * Reads an argument list into views; a placeholder holds no value, so it is skipped but keeps its index.
     *
     * @return list<CallArgument>
     */
    public static function readArgumentList(SourceFile $source, Node $argumentList): array
    {
        $arguments = [];
        foreach ($source->getChildren($argumentList) as $index => $argument) {
            $variant = $source->getChildren($argument)[0] ?? null;
            if ($variant === null) {
                continue;
            }

            $named = match ($variant->kind) {
                NodeKind::NamedArgument => true,
                NodeKind::PositionalArgument => false,
                default => null,
            };

            if ($named === null) {
                continue;
            }

            $parts = $source->getChildren($variant);
            $value = $parts[$named ? 1 : 0] ?? null;
            if ($value === null) {
                continue;
            }

            $arguments[] = new CallArgument(
                $index,
                $argument,
                self::unwrapExpression($source, $value),
                $named ? $source->getText($parts[0]) : null,
                // `name: ...$value` is not valid PHP, so only a positional argument unpacks.
                !$named && str_starts_with($source->getText($variant), '...'),
            );
        }

        return $arguments;
    }

    /**
     * The unnamed argument at `$index`, else the first named one in `$names`, as `Invocation::getArgument()` selects.
     *
     * @param list<CallArgument> $arguments
     */
    public static function selectArgument(array $arguments, int $index, string ...$names): ?CallArgument
    {
        foreach ($arguments as $argument) {
            if ($argument->index === $index && $argument->name === null) {
                return $argument;
            }
        }

        foreach ($arguments as $argument) {
            if ($argument->name !== null && in_array($argument->name, $names, true)) {
                return $argument;
            }
        }

        return null;
    }

    /** Descends through `Expression` wrappers to the node they hold. */
    public static function unwrapExpression(SourceFile $source, Node $node): Node
    {
        while ($node->kind === NodeKind::Expression) {
            $next = $source->getChildren($node)[0] ?? null;
            if ($next === null) {
                break;
            }

            $node = $next;
        }

        return $node;
    }
}
