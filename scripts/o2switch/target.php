<?php
/** The two hosting targets. Each owns its root, checkout, token, database, lock and cron. */
declare(strict_types=1);

final class ChessTarget
{
    public static function config(string $target, string $root, string $php): array
    {
        [$branch, $url] = match ($target) {
            'preprod' => ['develop', 'https://preprod.chessopening.starbugstone.com'],
            'production' => ['main', 'https://chessopening.starbugstone.com'],
            default => throw new RuntimeException('Choose preprod or production.'),
        };
        if (!preg_match('~^/home/([A-Za-z0-9_-]+)/(?:[A-Za-z0-9_-]+/)*[A-Za-z0-9_-]+$~D', $root, $match)) {
            throw new RuntimeException('Use an absolute deployment root under /home, without a trailing slash.');
        }
        if (($target === 'preprod') !== str_ends_with($root, '-preprod')) {
            throw new RuntimeException('Only the preprod root, and always the preprod root, must end in -preprod.');
        }

        return array_replace(self::read(__DIR__.'/config.example.json'), [
            'root' => $root,
            // Separate checkouts: a fetch for one target must not move the other's FETCH_HEAD.
            'repository_path' => "/home/$match[1]/repositories/".basename($root),
            'branch' => $branch,
            'url' => $url,
            'token_file' => "$root/shared/github-token",
            'php_bin' => $php,
            'composer_bin' => '/usr/local/bin/composer',
            'node_bin_dir' => '/opt/alt/alt-nodejs24/root/usr/bin',
            'custom_build_script' => "$root/control/build.sh",
            'custom_prepare_script' => "$root/control/prepare.sh",
        ]);
    }

    /** Runs before any file is replaced, so a mistyped target cannot repurpose a site. */
    public static function check(string $target, array $expected): void
    {
        $actual = self::configured($expected['root']);
        if ($actual === null) return;
        $keys = ['root', 'github_repository', 'branch', 'workflow', 'url'];
        // Production predates this file; its operator may have chosen another checkout or token path.
        if ($target === 'preprod') array_push($keys, 'repository_path', 'token_file');
        foreach ($keys as $key) {
            if (($actual[$key] ?? null) !== $expected[$key]) throw new RuntimeException("Existing $key does not match the $target target. Nothing was changed.");
        }
    }

    /** Fills in fresh installations only. Existing configuration and secrets are never rewritten. */
    public static function configure(string $target, array $expected): void
    {
        $root = $expected['root'];
        if (self::configured($root) === null) {
            self::save("$root/control/config.json", json_encode($expected, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
        }
        $env = "$root/shared/.env.local";
        if (is_link($env)) throw new RuntimeException('Refusing symlinked shared/.env.local.');
        if (file_get_contents($env) === file_get_contents(__DIR__.'/app.env.example')) {
            $example = file_get_contents(__DIR__.($target === 'preprod' ? '/preprod.env.example' : '/app.env.example'));
            self::save($env, str_replace('REPLACE_WITH_RANDOM_64_HEX_CHARACTERS', bin2hex(random_bytes(32)), $example));
        }
    }

    /** Null while config.json is absent or still the placeholder written by install.sh. */
    private static function configured(string $root): ?array
    {
        $path = "$root/control/config.json";
        if (is_link($path)) throw new RuntimeException('Refusing symlinked control/config.json.');
        if (!is_file($path)) return null;
        $config = self::read($path);

        return str_starts_with($config['root'] ?? '', '/home/CPANEL_USER/') ? null : $config;
    }

    private static function read(string $path): array
    {
        return json_decode(file_get_contents($path), true, 32, JSON_THROW_ON_ERROR);
    }

    private static function save(string $path, string $contents): void
    {
        $temporary = tempnam(dirname($path), '.target-');
        if ($temporary === false || !chmod($temporary, 0600) || file_put_contents($temporary, $contents) !== strlen($contents) || !rename($temporary, $path)) {
            throw new RuntimeException('Cannot save private configuration.');
        }
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    umask(0077);
    try {
        [, $action, $target, $root, $php] = $argv;
        $expected = ChessTarget::config($target, $root, $php);
        match ($action) {
            'check' => ChessTarget::check($target, $expected),
            'configure' => ChessTarget::configure($target, $expected),
        };
    } catch (Throwable $error) {
        fwrite(STDERR, $error->getMessage()."\n");
        exit(1);
    }
}
