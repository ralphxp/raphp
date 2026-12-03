<?php

declare(strict_types=1);

/*
 * Writes the API reference (docs/api/) from the code: every class, interface, enum and trait under php/src that is
 * not in an `Internal` namespace and not marked `@internal`, with its public constants, properties and methods and
 * their doc comments. Uses reflection only, so it needs nothing beyond the project's autoloader.
 *
 *   php tools/apiref/generate.php            write docs/api/
 *   php tools/apiref/generate.php --check    exit 1 if docs/api/ is not what the code would give (make check)
 */

$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';

$arguments = $_SERVER['argv'] ?? [];
$check = is_array($arguments) && in_array('--check', $arguments, true);
$outDir = $root . '/docs/api';

/** @return list<class-string> */
function publicTypes(string $src): array
{
    $found = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS));
    /** @var SplFileInfo $file */
    foreach ($files as $file) {
        $path = $file->getPathname();
        // functions.php holds functions, not a class (Raphp\Async): Composer loads it, and the guide describes them.
        if (!str_ends_with($path, '.php') || str_contains($path, '/Internal/') || basename($path) === 'functions.php') {
            continue;
        }
        $name = 'Raphp\\' . str_replace('/', '\\', substr($path, strlen($src) + 1, -4));
        if (!class_exists($name) && !interface_exists($name) && !enum_exists($name) && !trait_exists($name)) {
            fwrite(STDERR, "apiref: {$path} does not declare {$name}\n");
            exit(2);
        }
        $doc = (new ReflectionClass($name))->getDocComment();
        if (is_string($doc) && preg_match('/^\s*(?:\/\*)?\*\s*@internal\b/m', $doc) === 1) {
            continue;
        }
        $found[] = $name;
    }
    sort($found);

    return $found;
}

/** @return array{text: string, tags: list<array{string, string}>} */
function parseDoc(string|false $doc): array
{
    if ($doc === false) {
        return ['text' => '', 'tags' => []];
    }
    $lines = preg_split('/\R/', trim(substr($doc, 3, -2)));
    $text = [];
    $tags = [];
    foreach ($lines === false ? [] : $lines as $line) {
        $line = preg_replace('/^\s*\* ?/', '', $line) ?? $line;
        if (preg_match('/^@([\w-]+)\s*(.*)$/', $line, $m) === 1) {
            $tags[] = [$m[1], $m[2]];
        } elseif ($tags !== [] && trim($line) !== '') {
            $tags[count($tags) - 1][1] .= ' ' . trim($line);
        } elseif ($tags === []) {
            $text[] = rtrim($line);
        }
    }

    $inline = static fn(string $s): string => preg_replace('/\{@(?:see|link) ([^}\s]+)[^}]*\}/', '`$1`', $s) ?? $s;

    return [
        'text' => $inline(trim(implode("\n", $text))),
        'tags' => array_map(static fn(array $t): array => [$t[0], $inline($t[1])], $tags),
    ];
}

/** @param list<array{string, string}> $tags */
function renderTags(array $tags): string
{
    $shown = ['param', 'return', 'throws', 'template', 'implements', 'extends', 'deprecated', 'see'];
    $out = '';
    foreach ($tags as [$name, $value]) {
        if (in_array($name, $shown, true)) {
            $out .= "- `@{$name}` " . trim($value) . "\n";
        }
    }

    return $out;
}

function type(?ReflectionType $type): string
{
    return $type === null ? '' : (string) $type;
}

function parameter(ReflectionParameter $p): string
{
    $s = '';
    if ($p->isPromoted()) {
        $declaring = $p->getDeclaringClass();
        if ($declaring !== null) {
            $property = $declaring->getProperty($p->getName());
            $s .= $property->isPublic() ? 'public ' : ($property->isProtected() ? 'protected ' : 'private ');
            $s .= $property->isReadOnly() && !$declaring->isReadOnly() ? 'readonly ' : '';
        }
    }
    $s .= $p->hasType() ? type($p->getType()) . ' ' : '';
    $s .= ($p->isPassedByReference() ? '&' : '') . ($p->isVariadic() ? '...' : '') . '$' . $p->getName();
    if ($p->isDefaultValueAvailable() && preg_match('/ = (.*) \]$/s', (string) $p, $m) === 1) {
        $s .= ' = ' . $m[1];
    }

    return $s;
}

function signature(ReflectionMethod $m): string
{
    $mods = implode(' ', Reflection::getModifierNames($m->getModifiers()));
    $params = array_map(parameter(...), $m->getParameters());
    $list = implode(', ', $params);
    if (strlen($list) > 90) {
        $list = "\n    " . implode(",\n    ", $params) . ",\n";
    }
    $return = $m->hasReturnType() ? ': ' . type($m->getReturnType()) : '';

    return "{$mods} function {$m->getName()}({$list}){$return}";
}

/** @param ReflectionClass<object> $c */
function kind(ReflectionClass $c): string
{
    return match (true) {
        $c->isEnum() => 'enum',
        $c->isInterface() => 'interface',
        $c->isTrait() => 'trait',
        default => trim(($c->isAbstract() ? 'abstract ' : '') . ($c->isFinal() ? 'final ' : '') . ($c->isReadOnly() ? 'readonly ' : '') . 'class'),
    };
}

/** @param class-string $name */
function renderClass(string $name): string
{
    $c = new ReflectionClass($name);
    $enum = $c->isEnum() && is_subclass_of($name, UnitEnum::class) ? new ReflectionEnum($name) : null;
    $out = "## {$c->getShortName()}\n\n";
    $head = '`' . kind($c) . ' ' . $name . '`';
    $backing = $enum?->getBackingType();
    if ($backing instanceof ReflectionType) {
        $head .= ': `' . type($backing) . '`';
    }
    $parent = $c->getParentClass();
    if ($parent !== false) {
        $head .= ' extends `' . $parent->getName() . '`';
    }
    $own = $c->getInterfaceNames();
    if ($parent !== false) {
        $own = array_values(array_diff($own, $parent->getInterfaceNames()));
    }
    $own = array_values(array_filter($own, static fn(string $i): bool => !in_array($i, ['UnitEnum', 'BackedEnum', 'Stringable'], true) || $c->isInterface()));
    if ($own !== []) {
        $head .= ($c->isInterface() ? ' extends ' : ' implements ') . implode(', ', array_map(static fn(string $i): string => "`{$i}`", $own));
    }
    $out .= $head . "\n\n";
    $doc = parseDoc($c->getDocComment());
    $out .= $doc['text'] !== '' ? $doc['text'] . "\n\n" : '';
    $tags = renderTags($doc['tags']);
    $out .= $tags !== '' ? $tags . "\n" : '';

    if ($enum !== null) {
        $cases = [];
        foreach ($enum->getCases() as $case) {
            $value = $case instanceof ReflectionEnumBackedCase ? ' = ' . var_export($case->getBackingValue(), true) : '';
            $summary = parseDoc($case->getDocComment())['text'];
            $cases[] = "- `{$case->getName()}{$value}`" . ($summary !== '' ? ': ' . str_replace("\n", ' ', $summary) : '');
        }
        $out .= $cases !== [] ? "Cases:\n\n" . implode("\n", $cases) . "\n\n" : '';
    }

    $constants = [];
    foreach ($c->getReflectionConstants(ReflectionClassConstant::IS_PUBLIC) as $k) {
        if ($k->getDeclaringClass()->getName() !== $name || $k->isEnumCase()) {
            continue;
        }
        $value = $k->getValue();
        $shown = is_scalar($value) || $value === null ? var_export($value, true) : get_debug_type($value);
        $summary = parseDoc($k->getDocComment())['text'];
        $constants[] = "- `{$k->getName()} = {$shown}`" . ($summary !== '' ? ': ' . str_replace("\n", ' ', $summary) : '');
    }
    $out .= $constants !== [] ? "Constants:\n\n" . implode("\n", $constants) . "\n\n" : '';

    $properties = [];
    foreach ($c->getProperties(ReflectionProperty::IS_PUBLIC) as $p) {
        if ($p->getDeclaringClass()->getName() !== $name || $p->isPromoted() || ($c->isEnum() && in_array($p->getName(), ['name', 'value'], true))) {
            continue;
        }
        $summary = parseDoc($p->getDocComment())['text'];
        $properties[] = '- `' . trim(($p->isReadOnly() ? 'readonly ' : '') . type($p->getType()) . ' $' . $p->getName()) . '`' . ($summary !== '' ? ': ' . str_replace("\n", ' ', $summary) : '');
    }
    $out .= $properties !== [] ? "Properties:\n\n" . implode("\n", $properties) . "\n\n" : '';

    foreach ($c->getMethods(ReflectionMethod::IS_PUBLIC) as $m) {
        if ($m->getDeclaringClass()->getName() !== $name || ($c->isEnum() && in_array($m->getName(), ['cases', 'from', 'tryFrom'], true))) {
            continue;
        }
        $mdoc = parseDoc($m->getDocComment());
        if (preg_match('/^\s*(?:\/\*)?\*\s*@internal\b/m', (string) $m->getDocComment()) === 1) {
            continue;
        }
        $out .= "### {$c->getShortName()}::{$m->getName()}()\n\n```php\n" . signature($m) . "\n```\n\n";
        $out .= $mdoc['text'] !== '' ? $mdoc['text'] . "\n\n" : '';
        $tags = renderTags($mdoc['tags']);
        $out .= $tags !== '' ? $tags . "\n" : '';
    }

    return $out;
}

$types = publicTypes($root . '/php/src');
$byNamespace = [];
foreach ($types as $t) {
    $byNamespace[substr($t, 0, (int) strrpos($t, '\\'))][] = $t;
}
ksort($byNamespace);

$files = [];
$index = "# API reference\n\nGenerated from the code by `tools/apiref/generate.php` (`make api`); do not edit by hand. "
    . "It lists every public class, interface and enum of `php/src`, except those in an `Internal` namespace or marked `@internal`, "
    . "which may change without notice. For how the pieces fit together, read the guides in [`../guide/`](../guide/).\n\n"
    . "| Namespace | Types |\n|---|---|\n";
foreach ($byNamespace as $ns => $list) {
    $file = str_replace('\\', '-', substr($ns, strlen('Raphp\\'))) . '.md';
    $body = "# `{$ns}`\n\nGenerated from the code; do not edit by hand ([index](README.md)).\n\n";
    foreach ($list as $t) {
        $body .= renderClass($t);
    }
    $files[$file] = rtrim(preg_replace("/\n{3,}/", "\n\n", $body) ?? $body) . "\n";
    $names = implode(', ', array_map(static fn(string $t): string => '`' . substr($t, strlen($ns) + 1) . '`', $list));
    $index .= "| [`{$ns}`]({$file}) | {$names} |\n";
}
$files['README.md'] = $index;

$listing = is_dir($outDir) ? scandir($outDir) : [];
$existing = $listing === false ? [] : array_values(array_diff($listing, ['.', '..']));
if ($check) {
    $stale = [];
    foreach ($files as $file => $content) {
        if (@file_get_contents("{$outDir}/{$file}") !== $content) {
            $stale[] = $file;
        }
    }
    $stale = array_merge($stale, array_values(array_diff($existing, array_keys($files))));
    if ($stale !== []) {
        fwrite(STDERR, 'docs/api is out of date (' . implode(', ', $stale) . "); run `make api`\n");
        exit(1);
    }
    echo "docs/api is up to date\n";
    exit(0);
}

if (!is_dir($outDir)) {
    mkdir($outDir, 0o755, true);
}
foreach (array_diff($existing, array_keys($files)) as $old) {
    unlink("{$outDir}/{$old}");
}
foreach ($files as $file => $content) {
    file_put_contents("{$outDir}/{$file}", $content);
}
echo count($types) . ' types in ' . (count($files) - 1) . " namespaces written to docs/api\n";
