+++
title = "Syntax nodes and source files"
description = "Traverse Mago syntax snapshots without reparsing PHP."
nav_order = 20
nav_section = "Extensions"
nav_subsection = "PHP SDK"
+++
# Syntax nodes and source files

Mago parses PHP in Rust and sends extensions an immutable concrete syntax tree. Extensions should use this view instead of invoking another PHP parser.

## Source files

`Mago\Sdk\Syntax\SourceFile` exposes:

| Property | Description |
| :--- | :--- |
| `phpVersion` | PHP language version selected by Mago. |
| `path` | Logical source name supplied by Mago. It may be relative, absolute, or synthetic for an in-memory source. |
| `contents` | Source bytes retained for this snapshot. Complete snapshots contain the exact in-memory bytes parsed by Mago; a targeted snapshot without `SourceText` contains an empty string. |

Spans always use byte offsets from Mago's original in-memory source, not Unicode character positions or line/column pairs. Read text from `contents` only when the callback contract includes source bytes.

## Nodes and spans

Each `Node` has a stable identifier within its snapshot, a `NodeKind`, a half-open `Span`, and an optional parent identifier.

```php
$text = $source->getText($node);
$parent = $source->getParent($node);
$children = $source->getChildren($node);
$ancestors = $source->getAncestors($node);
$calls = $source->getDescendants($node, NodeKind::FunctionCall);
```

`Span::$start` is inclusive and `Span::$end` is exclusive. `length()` returns their difference. `contains()` tests full range containment.

The traversal methods operate only on nodes included in the current snapshot. Codebase-scan snapshots and `FileAnalysis::getSourceFile()` contain complete syntax. Linter and targeted-analysis snapshots are deliberately filtered to active targets and requested structural data; do not assume `getNodes()` represents every node in the original file.

## Target nodes

`getTargetNodes()` returns the nodes Mago selected for the current callback family. For a linter request, these are nodes matching at least one active rule. Targeted analyzer contexts already expose their current `node` directly.

`getNodes(?NodeKind $kind)` returns every available node in the snapshot, optionally filtered by kind. Use targeted access where possible; broad PHP-side scans defeat native filtering.

## Text and names

`getText(Node|Span $selection)` returns the exact retained bytes for a range. If a targeted snapshot omitted `SourceText`, any non-empty original span lies outside its empty `contents` and `getText()` throws `InvalidArgumentException`. `getResolvedName()` looks up the semantic name whose span starts at the selection's start offset:

```php
$resolved = $source->getResolvedName($callNode);
if ($resolved !== null) {
    $resolved->name;     // e.g. Psl\Iter\any
    $resolved->span;     // range of the name in source
    $resolved->imported; // whether an import participated
}
```

Use resolved names instead of manually interpreting namespaces and imports. `getResolvedNames($within)` returns all available names, optionally restricted to a node or span.

## Enclosing class

A filtered snapshot holds each target's own subtree and nothing above it, so `getAncestors()` on a target answers an empty list — the ancestors were never sent. That leaves a rule about a *call* unable to ask the question that usually decides whether the call matters: whose class is this? The name travels beside the target instead:

```php
$class = $source->getEnclosingClassName($targetNode);  // e.g. App\Controller\InvoiceController
```

The answer is the resolved name of the nearest enclosing class, interface, trait, or enum. It is `null` in three cases, which are worth telling apart:

- the target is at file level — in a plain function, in a closure outside a class, or directly in the file;
- its nearest class-like is an anonymous class, which has no name to report and is not the class around it either;
- the node passed is not a target of the current request, since only targets carry the name.

Because of that last case, a linter rule should ask through its context, which always refers to the node the rule was invoked for:

```php
public function lint(LintContext $context): void
{
    if ($context->getEnclosingClassName() === null) {
        return; // not interested in calls outside a class
    }
}
```

This is what makes a contextual rule keep its target. The alternative was to subscribe to `NodeKind::Class_` and walk down to the calls, which costs the rule its precision: every rule that needs context becomes a whole-class visitor, and a call in a plain function or a closure at file level stops being seen at all.

## Literal strings

`getLiteralString(Node $node)` returns the decoded value of an included literal-string node when the protocol supplied a literal table. Codebase-scan snapshots include this table. Linter snapshots, targeted-analysis snapshots, and lazy complete `FileAnalysis` snapshots currently do not, so this method returns `null` for them even when the node is a literal string.

## Comment trivia

Mago's native syntax tree treats comments and whitespace as trivia. Extension snapshots intentionally serialize only comment trivia; the PHP SDK has no whitespace `TriviaKind`. This keeps snapshots smaller because exact whitespace already remains in the source bytes.

`getTrivia()` therefore returns the comments retained by the current snapshot as `Trivia` values. `TriviaKind` distinguishes single-line, multi-line, hash, and docblock comments. Read the comment text through its span:

```php
foreach ($source->getTrivia() as $comment) {
    $text = $source->getText($comment->span);
}
```

When an extension needs whitespace, inspect the relevant range of `SourceFile::$contents` rather than expecting a trivia record. A targeted analyzer hook must request `FileAnalysisRequirement::SourceText` when it needs those bytes.

## Call expressions

`CallExpression` provides a structured view over function, instance-method, null-safe-method, and static-method calls:

```php
$call = CallExpression::fromNode($source, $node);

$call->isFunction();
$call->isMethod();
$call->isStaticMethod();
$call->getName($source);

foreach ($call->arguments as $argument) {
    $argument->index;
    $argument->name;
    $argument->unpacked;
    $argument->value;
}
```

`fromNode()` throws when its input is not a supported call node or the retained node is missing the expected call structure. `fromExpression()` unwraps expression and call wrappers and returns `null` when the selection is not a supported call.

For analyzer providers, prefer the semantic `Invocation` supplied by the provider context. `CallExpression` is primarily useful to syntax-driven linter and analysis hooks.

## Attributes

`AttributeExpression` provides the same argument view over an attribute:

```php
$attribute = AttributeExpression::fromNode($source, $node);

$attribute->getName($source);          // as written
$attribute->getResolvedName($source);  // resolved against imports and namespace
$attribute->hasArgumentList();         // `#[Foo]` is false, `#[Foo()]` is true
$attribute->arguments;                 // list<CallArgument>, as for a call
```

A rule may target `NodeKind::Attribute` for one attribute, or `NodeKind::AttributeList` for everything written in one `#[...]` group:

```php
foreach (AttributeExpression::fromList($source, $node) as $attribute) {
    // ...
}
```

`fromNode()` throws when its input is not an attribute node or the retained node is missing the expected attribute structure; `fromList()` throws when its input is not an attribute-list node. PHP rejects unpacking and placeholders in an attribute, but the view reports what is written: an unpacked argument has `$unpacked` set, and a placeholder is skipped while the arguments after it keep their index.

A linter rule receives the targeted subtree only, so `getParent()` on an attribute target may be `null`. To relate attributes to the declaration they decorate, target the declaration and pass its `AttributeList` children to `fromList()`.

For analyzer plugins, prefer `AttributeMetadata` from the codebase metadata. `AttributeExpression` is primarily useful to syntax-driven linter and analysis hooks.

## Selecting one argument

Both views select an argument as `Invocation::getArgument()` does: the unnamed argument at the index, otherwise the first named argument called one of the given names.

```php
// #[IsGranted('ROLE_HR', subject: 'invoice')] and #[IsGranted(attribute: 'ROLE_HR')]
$granted = $attribute->getArgument(0, 'attribute');
```

The index is `CallArgument::$index`, the source order. PHP writes every positional argument before the named ones, so a named argument at the index is not returned for it: on `f($a, b: $b)`, `getArgument(1)` is `null` while `arguments[1]` is `b: $b`.

An unpacked argument keeps its own index: on `f(...$args)`, `getArgument(0)` is the spread, with `$unpacked` set, and `getArgument(1)` is `null` even though the spread may fill that parameter.

Names are compared as written, without knowing what is called. A subclass or a later release can rename a parameter, and an argument written for it carries the new name, so pass every name the parameter is known by: `getArgument(1, 'subject', 'target')`. Mapping an argument to the parameter it binds needs the callee's signature, which analyzer plugins get from the codebase metadata and linter rules do not have.

## Generated node kinds

`NodeKind` is generated from Mago's syntax model by `just regen-sdk-node-kinds`. Its string values are the wire names used by the matched Mago and SDK release. Compare enum cases rather than depending on raw strings across releases.
