<?php

declare(strict_types=1);

namespace Jiannius\Playbook\Support;

use Laravel\Boost\Support\TestbenchProjectManager;

/**
 * The repo playbook manages: where boost.json, AGENTS.md and .claude/ are committed.
 *
 * In an app that is base_path(). Under `vendor/bin/testbench`, base_path() is Testbench's
 * throwaway skeleton in vendor/, and the repo is the Testbench working path. TESTBENCH_CORE is
 * defined only by that binary, never by artisan or Pest, so an app that merely requires
 * orchestra/testbench stays an app. Boost 2.11 keys its own paths off the same predicate, so the
 * two always agree on where the repo is.
 */
final class Repo
{
    /** Agents that need an app: a database holding real data, or a site to serve. */
    public const APP_ONLY_AGENTS = ['data-backfill', 'data-import', 'data-investigator', 'qa-tester'];

    /** Skills that need a served app, or write an app's docs. */
    public const APP_ONLY_SKILLS = ['jiannius-qa-tester', 'jiannius-ui-review', 'jiannius-use-cases'];

    private static ?string $fakePackageRoot = null;

    public static function isPackage(): bool
    {
        return self::$fakePackageRoot !== null
            || (function_exists('Orchestra\Sidekick\is_testbench_cli') && \Orchestra\Sidekick\is_testbench_cli());
    }

    public static function path(string $path = ''): string
    {
        return match (true) {
            self::$fakePackageRoot !== null => rtrim(self::$fakePackageRoot, DIRECTORY_SEPARATOR)
                .($path === '' ? '' : DIRECTORY_SEPARATOR.ltrim($path, DIRECTORY_SEPARATOR)),
            self::isPackage() => \Orchestra\Sidekick\working_path($path),
            default => base_path($path),
        };
    }

    /** For fix lines: `php artisan boost:update`, or `vendor/bin/testbench boost:update` in a package. */
    public static function command(string $command): string
    {
        return (self::isPackage() ? 'vendor/bin/testbench ' : 'php artisan ').$command;
    }

    /**
     * The way out of an agent name clash. An app can opt the name out in config/playbook.php; a
     * package has no config file, so it can only rename or delete its own agent.
     */
    public static function clashFix(string $name): string
    {
        return self::isPackage()
            ? 'Rename or delete yours.'
            : sprintf('Opt out of %1$s in config/playbook.php to keep yours, or delete it.', $name);
    }

    /** Boost writes to the package root, not the skeleton, from 2.11.0. */
    public static function boostSupportsPackages(): bool
    {
        return class_exists(TestbenchProjectManager::class);
    }

    /**
     * Why package mode cannot run here, or null when it can (or when this is not a package).
     * Both checks stop a write that would land in the wrong place.
     */
    public static function packageProblem(): ?string
    {
        if (! self::isPackage()) {
            return null;
        }

        if (! self::boostSupportsPackages()) {
            return 'playbook needs laravel/boost 2.11 or later in a package: older Boost writes boost.json and the skills into Testbench\'s skeleton under vendor/. Run [composer update laravel/boost -W].';
        }

        $cwd = getcwd();
        $root = realpath(self::path());

        if ($cwd === false || $root === false || realpath($cwd) !== $root) {
            return 'Run this from the package root ('.self::path().'). Boost writes AGENTS.md relative to the directory you run it from.';
        }

        return null;
    }

    /**
     * Skills Boost will not install here: the repo's own list, plus the app-only skills in a package.
     *
     * @return list<string>
     */
    public static function excludedSkills(): array
    {
        $configured = array_map('strval', (array) config('boost.skills.exclude', []));

        return array_values(array_unique(self::isPackage()
            ? [...$configured, ...self::APP_ONLY_SKILLS]
            : $configured));
    }

    /** @internal Tests only. */
    public static function fakePackage(?string $root): void
    {
        self::$fakePackageRoot = $root;
    }
}
