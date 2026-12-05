<?php

declare(strict_types=1);

namespace Raphp\Core\App;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * `raphp new NAME [--web]` (D101): a new application from one of Raphp's project templates, the folders of `project/`
 * (`raphp/project`). The kinds: `web` now; `gui` and `mobile` are planned and say so.
 */
final readonly class NewProject
{
    /** The kinds of project, and why one has no template yet. */
    public const array KINDS = [
        'web' => null,
        'gui' => 'the gui template waits for the GUI work, which is halted',
        'mobile' => 'the mobile template (cross-platform) is not started',
    ];

    /** What a template folder may hold that a new application does not take. */
    private const array LEFT_OUT = ['vendor', 'composer.lock', '.env'];

    private string $templates;

    /** @param string|null $templates the folder of the templates; null for this framework's own `project/` */
    public function __construct(?string $templates = null)
    {
        $this->templates = $templates ?? \dirname(__DIR__, 4) . '/project';
    }

    /**
     * Makes the application; returns what to tell the developer, or throws with why it could not.
     *
     * @throws AppException when the kind has no template, or the folder exists and is not empty
     */
    public function create(string $kind, string $target): string
    {
        if (!\array_key_exists($kind, self::KINDS)) {
            throw new AppException("there is no {$kind} project: the kinds are " . implode(', ', array_keys(self::KINDS)));
        }
        $missing = self::KINDS[$kind];
        if ($missing !== null) {
            throw new AppException("not available yet: {$missing}");
        }
        $template = "{$this->templates}/{$kind}";
        if (!is_dir($template)) {
            throw new AppException("the {$kind} template is not there ({$template})");
        }
        if (file_exists($target) && (!is_dir($target) || (new FilesystemIterator($target))->valid())) {
            throw new AppException("{$target} exists and is not an empty folder");
        }

        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($template, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
        foreach ($files as $file) {
            if (!$file instanceof SplFileInfo) {
                continue;
            }
            $relative = substr($file->getPathname(), \strlen($template) + 1);
            if (\in_array(explode(\DIRECTORY_SEPARATOR, $relative)[0], self::LEFT_OUT, true)) {
                continue;
            }
            $to = "{$target}/{$relative}";
            if ($file->isDir()) {
                self::directory($to);
            } else {
                self::directory(\dirname($to));
                if (!@copy($file->getPathname(), $to)) {
                    throw new AppException("{$to} cannot be written");
                }
            }
        }
        if (is_file("{$target}/.env.example")) {
            copy("{$target}/.env.example", "{$target}/.env");
        }

        return "made {$target} ({$kind})\n\n  cd {$target}\n  composer install\n  vendor/bin/raphp serve\n";
    }

    private static function directory(string $path): void
    {
        if (!is_dir($path) && !@mkdir($path, 0o777, true) && !is_dir($path)) {
            throw new AppException("{$path} cannot be made");
        }
    }
}
