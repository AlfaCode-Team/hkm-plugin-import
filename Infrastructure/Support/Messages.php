<?php

declare(strict_types=1);

namespace Plugins\Import\Infrastructure\Support;

/**
 * Operator-facing copy, kept in `resources/lang/{locale}/cli.php`.
 *
 * Reads through `trans_or()` when the i18n plugin is loaded, so a project can
 * override one line without copying the file (lang groups merge across the
 * project-first cascade). Without it, the English catalogue shipped here answers
 * directly — a plugin must not print raw keys just because a sibling is absent.
 */
final class Messages
{
    /** @var array<string,string> */
    private array $english;

    public function __construct(?string $file = null)
    {
        $path          = $file ?? \dirname(__DIR__, 2) . '/resources/lang/en/cli.php';
        $loaded        = is_file($path) ? require $path : [];
        $this->english = \is_array($loaded) ? $loaded : [];
    }

    /** @param array<string,scalar> $replace */
    public function get(string $key, array $replace = []): string
    {
        $default = $this->english[$key] ?? $key;

        if (\function_exists('trans_or')) {
            return trans_or('import::cli.' . $key, $default, $replace);
        }

        foreach ($replace as $name => $value) {
            $default = str_replace(':' . $name, (string) $value, $default);
        }

        return $default;
    }
}
