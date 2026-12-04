#![allow(clippy::expect_used, clippy::missing_panics_doc, clippy::unwrap_used)]

mod common;

use std::borrow::Cow;
use std::num::NonZeroUsize;
use std::path::Path;
use std::sync::Arc;

use mago_allocator::LocalArena;
use mago_database::file::File;
use mago_extension::WorkerCommand;
use mago_extension::WorkerPool;
use mago_extension::WorkerPoolOptions;
use mago_linter::Linter;
use mago_linter::external::ExternalLinter;
use mago_linter::settings::Settings;
use mago_names::resolver::NameResolver;
use mago_php_version::PHPVersion;
use mago_syntax::parser::parse_file;

const SOURCE: &[u8] = br#"<?php

namespace App;

use Acme\Security\IsGranted;

final class Controller
{
    #[IsGranted('ROLE_HR', subject: 'invoice', message: 'You need it')]
    public function promote(): void {}

    #[IsGranted(attribute: 'ROLE_ADMIN')]
    public function demote(): void {}

    #[Bare, Second('only')]
    public function bare(): void {}

    #[Parens()]
    public function parens(): void {}

    #[Placeholder(?, 'after')]
    public function placeholder(): void {}

    public function report(array $rest): void
    {
        describe('first', 'second', subject: 'named');
        describe('first', subject: 'named');
        describe('first', target: 'renamed');
        spread(...$rest);
    }
}
"#;

/// Drives the real linter so the whole path — Rust snapshot, protocol, PHP views — is under test.
#[test]
fn external_linter_reads_attribute_and_call_arguments() -> Result<(), Box<dyn std::error::Error>> {
    let repository = Path::new(env!("CARGO_MANIFEST_DIR"));
    if !common::php_sdk_is_available(repository, "the external linter argument-view test") {
        return Ok(());
    }

    let command = WorkerCommand::new("php")
        .with_argument(repository.join("composer/tests/Sdk/worker.php"))
        .with_current_directory(repository);
    let pool = WorkerPool::spawn(command, NonZeroUsize::MIN, WorkerPoolOptions::default())?;
    let external = ExternalLinter::initialize([Arc::new(pool)], PHPVersion::PHP85)?;

    let file = File::ephemeral(Cow::Borrowed(b"src/Controller.php"), Cow::Borrowed(SOURCE));
    let arena = LocalArena::new();
    let program = parse_file(&arena, &file);
    let resolved_names = NameResolver::new(&arena).resolve(program);
    let settings = Settings { php_version: PHPVersion::PHP85, ..Settings::default() };
    let only = vec!["mago-sdk-test/argument-view".to_owned()];
    let linter = Linter::new(&arena, &settings, Some(&only), false);

    let issues = linter.lint_with_external(&file, program, &resolved_names, &external)?;
    let mut messages = issues
        .iter()
        .filter(|issue| issue.code.as_deref() == Some("mago-sdk-test/argument-view"))
        .map(|issue| issue.message.clone())
        .collect::<Vec<_>>();
    messages.sort();

    assert_eq!(
        messages,
        vec![
            // One `#[...]` group of two: `fromList()` reads both, and `#[Bare]` is not `#[Bare()]`.
            "attribute name=Bare resolved=App\\Bare parens=no count=0 [] first=- attribute=-".to_owned(),
            // Written by name only: no unnamed argument at index 0, so the name decides.
            "attribute name=IsGranted resolved=Acme\\Security\\IsGranted parens=yes count=1 \
             [0:attribute='ROLE_ADMIN'] first=- attribute='ROLE_ADMIN'"
                .to_owned(),
            "attribute name=IsGranted resolved=Acme\\Security\\IsGranted parens=yes count=3 \
             [0='ROLE_HR' 1:subject='invoice' 2:message='You need it'] first='ROLE_HR' attribute='ROLE_HR'"
                .to_owned(),
            // Parentheses without arguments: an argument list, and nothing in it.
            "attribute name=Parens resolved=App\\Parens parens=yes count=0 [] first=- attribute=-".to_owned(),
            // A placeholder is a semantic error in an attribute, but it keeps its index.
            "attribute name=Placeholder resolved=App\\Placeholder parens=yes count=1 [1='after'] first=- \
             attribute=-"
                .to_owned(),
            "attribute name=Second resolved=App\\Second parens=yes count=1 [0='only'] first='only' \
             attribute='only'"
                .to_owned(),
            // A named argument at the asked index is not returned for that index.
            "call name=describe count=2 [0='first' 1:subject='named'] first='first' second=- subject='named'"
                .to_owned(),
            // Any of the given names selects the argument.
            "call name=describe count=2 [0='first' 1:target='renamed'] first='first' second=- subject='renamed'"
                .to_owned(),
            "call name=describe count=3 [0='first' 1='second' 2:subject='named'] first='first' \
             second='second' subject='named'"
                .to_owned(),
            // An unpacked argument keeps its own index and is flagged.
            "call name=spread count=1 [0...=$rest] first=$rest second=- subject=-".to_owned(),
        ]
    );

    Ok(())
}
