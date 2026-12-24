<?php

declare(strict_types=1);

use PHP_CodeSniffer\Standards\Generic\Sniffs\Arrays\DisallowLongArraySyntaxSniff;
use PHP_CodeSniffer\Standards\Generic\Sniffs\WhiteSpace\DisallowTabIndentSniff;
use PHP_CodeSniffer\Standards\PSR2\Sniffs\Methods\FunctionCallSignatureSniff;
use PHP_CodeSniffer\Standards\PSR2\Sniffs\Methods\MethodDeclarationSniff;
use PHP_CodeSniffer\Standards\PSR2\Sniffs\Namespaces\NamespaceDeclarationSniff;
use PHP_CodeSniffer\Standards\PSR2\Sniffs\Namespaces\UseDeclarationSniff;
use PHP_CodeSniffer\Standards\Squiz\Sniffs\Classes\ClassDeclarationSniff;
use PHP_CodeSniffer\Standards\Squiz\Sniffs\Classes\ClassFileNameSniff;
use PhpCsFixer\Fixer\ArrayNotation\ArraySyntaxFixer;
use PhpCsFixer\Fixer\ClassNotation\ClassAttributesSeparationFixer;
use PhpCsFixer\Fixer\ClassNotation\NoUnneededFinalMethodFixer;
use PhpCsFixer\Fixer\ClassNotation\OrderedClassElementsFixer;
use PhpCsFixer\Fixer\ClassNotation\SelfAccessorFixer;
use PhpCsFixer\Fixer\ControlStructure\TrailingCommaInMultilineFixer;
use PhpCsFixer\Fixer\FunctionNotation\NativeFunctionInvocationFixer;
use PhpCsFixer\Fixer\FunctionNotation\StaticLambdaFixer;
use PhpCsFixer\Fixer\Import\NoUnusedImportsFixer;
use PhpCsFixer\Fixer\Operator\BinaryOperatorSpacesFixer;
use PhpCsFixer\Fixer\Operator\NotOperatorWithSuccessorSpaceFixer;
use PhpCsFixer\Fixer\Phpdoc\NoSuperfluousPhpdocTagsFixer;
use PhpCsFixer\Fixer\Phpdoc\PhpdocNoAliasTagFixer;
use PhpCsFixer\Fixer\Phpdoc\PhpdocOrderFixer;
use PhpCsFixer\Fixer\PhpUnit\PhpUnitFqcnAnnotationFixer;
use PhpCsFixer\Fixer\PhpUnit\PhpUnitStrictFixer;
use PhpCsFixer\Fixer\ReturnNotation\NoUselessReturnFixer;
use PhpCsFixer\Fixer\Strict\DeclareStrictTypesFixer;
use PhpCsFixer\Fixer\StringNotation\SingleQuoteFixer;
use PhpCsFixer\Fixer\Whitespace\BlankLineBeforeStatementFixer;
use PhpCsFixer\Fixer\Whitespace\NoExtraBlankLinesFixer;
use PhpCsFixer\Fixer\Whitespace\NoWhitespaceInBlankLineFixer;
use SlevomatCodingStandard\Sniffs\Namespaces\UseFromSameNamespaceSniff;
use SlevomatCodingStandard\Sniffs\Namespaces\UselessAliasSniff;
use SlevomatCodingStandard\Sniffs\TypeHints\ClassConstantTypeHintSniff;
use SlevomatCodingStandard\Sniffs\TypeHints\ReturnTypeHintSniff;
use Symplify\EasyCodingStandard\Config\ECSConfig;

return ECSConfig::configure()->withPaths([
    __DIR__ . '/app',
    __DIR__ . '/bootstrap',
    __DIR__ . '/config',
    __DIR__ . '/routes',
    __DIR__ . '/tests',
    __DIR__ . '/tools/check_coverage.php',
    __DIR__ . '/artisan',
    __DIR__ . '/public/index.php',
    __DIR__ . '/ecs.php',
    __DIR__ . '/rector.php',
])->withRules([
    DisallowLongArraySyntaxSniff::class,
    DisallowTabIndentSniff::class,
    FunctionCallSignatureSniff::class,
    MethodDeclarationSniff::class,
    NamespaceDeclarationSniff::class,
    UseDeclarationSniff::class,
    ClassFileNameSniff::class,
    ClassDeclarationSniff::class,
    ArraySyntaxFixer::class,
    ClassAttributesSeparationFixer::class,
    NoUnusedImportsFixer::class,
    BinaryOperatorSpacesFixer::class,
    NoSuperfluousPhpdocTagsFixer::class,
    DeclareStrictTypesFixer::class,
    BlankLineBeforeStatementFixer::class,
    NoExtraBlankLinesFixer::class,
    NoWhitespaceInBlankLineFixer::class,
    SingleQuoteFixer::class,
    PhpdocOrderFixer::class,
    OrderedClassElementsFixer::class,
    NoUnneededFinalMethodFixer::class,
    NoUselessReturnFixer::class,
    UseFromSameNamespaceSniff::class,
    UselessAliasSniff::class,
    ReturnTypeHintSniff::class,
    ClassConstantTypeHintSniff::class,
    PhpUnitFqcnAnnotationFixer::class,
])->withConfiguredRule(TrailingCommaInMultilineFixer::class, [
    'elements' => ['arrays', 'arguments', 'parameters'],
])->withConfiguredRule(ClassAttributesSeparationFixer::class, [
    'elements' => [
        'method' => 'one',
        'property' => 'none',
        'trait_import' => 'none',
        'const' => 'none',
    ],
])->withConfiguredRule(NoSuperfluousPhpdocTagsFixer::class, [
    'remove_inheritdoc' => false,
])->withPreparedSets(
    psr12: true,
    common: true,
    cleanCode: true,
)->withPhpCsFixerSets(
    php84Migration: true,
    phpCsFixerRisky: true,
)->withSkip([
    __DIR__ . '/bootstrap/cache',
    StaticLambdaFixer::class,
    SelfAccessorFixer::class => [__DIR__ . '/app/Models'],
    PhpdocNoAliasTagFixer::class => [__DIR__ . '/app/Models'],
    NotOperatorWithSuccessorSpaceFixer::class,
    NativeFunctionInvocationFixer::class,
    PhpUnitStrictFixer::class,
]);
