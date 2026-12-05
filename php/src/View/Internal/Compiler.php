<?php

declare(strict_types=1);

namespace Raphp\View\Internal;

use Closure;
use ParseError;
use PhpToken;
use Raphp\View\ViewException;

/**
 * Turns a view's source into a closure, once, when the views are loaded (plan P11.5): rendering then reads no file
 * and compiles nothing. The view is the body of the closure, as it would be the body of a `require`d file. Its leading
 * `declare(...)` and `use ...;` statements are moved before the closure, where PHP allows them; the lines they took
 * are kept as blank lines, so an error's line is the line in the view's file.
 *
 * @internal
 */
final class Compiler
{
    private function __construct() {}

    /**
     * @return Closure(array<string, mixed>, Scope): void
     *
     * @throws ViewException when the view does not compile, with its file and line
     */
    public static function compile(string $source, string $file): Closure
    {
        $tokens = PhpToken::tokenize($source);
        $hoisted = [];
        $body = '';
        $inPhp = false;
        $leading = isset($tokens[0]) && $tokens[0]->is(T_OPEN_TAG);
        $count = \count($tokens);
        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            if ($token->is([T_OPEN_TAG, T_OPEN_TAG_WITH_ECHO])) {
                $inPhp = true;
            } elseif ($token->is(T_CLOSE_TAG)) {
                $inPhp = false;
                $leading = false;
            }
            if ($leading && $i > 0) {
                if ($token->is(T_NAMESPACE)) {
                    throw new ViewException("{$file}:{$token->line}: a view has no namespace (write `use` lines instead)");
                }
                if ($token->is([T_DECLARE, T_USE])) {
                    $statement = '';
                    for (; $i < $count; $i++) {
                        $statement .= $tokens[$i]->text;
                        if ($tokens[$i]->text === ';') {
                            break;
                        }
                    }
                    $hoisted[] = str_replace(["\r\n", "\r", "\n"], ' ', $statement);
                    $body .= str_repeat("\n", substr_count($statement, "\n")); // the view's lines stay where they were
                    continue;
                }
                if (!$token->isIgnorable()) {
                    $leading = false;
                }
            }
            $body .= $token->text;
        }

        $code = implode(' ', $hoisted)
            . ' return static function (array $__data, \\' . Scope::class . ' $__scope): void { extract($__scope->helpers()); extract($__data, EXTR_SKIP); unset($__data); ?>'
            . $body . ($inPhp ? "\n};" : '<?php };');
        try {
            $compiled = eval($code);
        } catch (ParseError $error) {
            throw new ViewException("{$file}:{$error->getLine()}: {$error->getMessage()}", 0, $error);
        }
        if (!$compiled instanceof Closure) {
            throw new ViewException("{$file}: the view does not compile to a closure"); // not reached: the code returns one
        }

        return $compiled;
    }
}
