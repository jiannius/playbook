<?php

declare(strict_types=1);

namespace Jiannius\Playbook\Tests;

use Jiannius\Playbook\Agents\HookSettings;
use Jiannius\Playbook\PlaybookServiceProvider;
use Jiannius\Playbook\Support\Repo;
use Laravel\Boost\BoostServiceProvider;
use Laravel\Boost\Install\GuidelineComposer;
use Laravel\Boost\Install\GuidelineConfig;
use Orchestra\Testbench\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected ?string $fakeProject = null;

    protected function getPackageProviders($app): array
    {
        return [
            BoostServiceProvider::class,
            PlaybookServiceProvider::class,
        ];
    }

    protected ?string $originalCwd = null;

    protected ?string $fakePackageRoot = null;

    /**
     * Make a throwaway directory the package root: Repo::path() resolves into it and the process
     * runs from it, as `vendor/bin/testbench` does. Undone in tearDown().
     */
    protected function fakePackageRoot(?string $root = null): string
    {
        $root ??= sys_get_temp_dir().'/playbook-package-'.bin2hex(random_bytes(6));

        is_dir($root) || mkdir($root, 0755, true);

        $this->originalCwd ??= getcwd() ?: null;
        $this->fakePackageRoot = $root;

        Repo::fakePackage($root);
        chdir($root);

        return $root;
    }

    /**
     * A fixture where the package root and the base path are one directory, with only what a package
     * installs: the repo-generic skills and agents, none of the app-only ones.
     */
    protected function fakePackageProject(): string
    {
        $dir = $this->fakeProject(boostJson(['skills' => ['jiannius-dev', 'jiannius-wrap-up']]));

        foreach (Repo::APP_ONLY_SKILLS as $skill) {
            exec('rm -rf '.escapeshellarg($dir.'/.claude/skills/'.$skill));
        }

        foreach (Repo::APP_ONLY_AGENTS as $agent) {
            @unlink($dir.'/.claude/agents/playbook/'.$agent.'.md');
        }

        return $this->fakePackageRoot($dir);
    }

    protected function tearDown(): void
    {
        Repo::fakePackage(null);

        if ($this->originalCwd !== null) {
            chdir($this->originalCwd);
        }

        if ($this->fakePackageRoot !== null && is_dir($this->fakePackageRoot) && $this->fakePackageRoot !== $this->fakeProject) {
            exec('rm -rf '.escapeshellarg($this->fakePackageRoot));
        }

        if ($this->fakeProject !== null && is_dir($this->fakeProject)) {
            exec('rm -rf '.escapeshellarg($this->fakeProject));
        }

        parent::tearDown();
    }

    /**
     * Build a throwaway project directory and point the app at it, so Boost's
     * base_path()-driven discovery reads our fixture instead of the workbench.
     *
     * @param  array<string, mixed>|null  $boostJson  null writes no boost.json at all
     */
    protected function fakeProject(?array $boostJson, ?string $claudeMd = null, bool $installSkills = true, bool $installAgents = true): string
    {
        $dir = sys_get_temp_dir().'/playbook-test-'.bin2hex(random_bytes(6));
        mkdir($dir.'/vendor/jiannius', 0755, true);

        file_put_contents(
            $dir.'/composer.json',
            json_encode(['require-dev' => ['jiannius/playbook' => '*']], JSON_PRETTY_PRINT)
        );

        // Boost 2.10+ lists installed packages from composer.lock, not composer.json, so a
        // fixture without a lock file has no packages and composes no guidelines at all.
        file_put_contents(
            $dir.'/composer.lock',
            json_encode(['packages' => [], 'packages-dev' => [['name' => 'jiannius/playbook', 'version' => 'dev-main']]], JSON_PRETTY_PRINT)
        );

        // Point at the real package so Boost discovers the real guidelines.
        symlink(dirname(__DIR__), $dir.'/vendor/jiannius/playbook');

        if ($boostJson !== null) {
            file_put_contents($dir.'/boost.json', json_encode($boostJson, JSON_PRETTY_PRINT));
        }

        if ($claudeMd !== null) {
            file_put_contents($dir.'/CLAUDE.md', $claudeMd);
        }

        if ($installSkills) {
            $this->installSkills($dir);
        }

        if ($installAgents) {
            $this->installAgents($dir);
        }

        $this->app->setBasePath($dir);

        // The package defaults Claude Code's guidelines to AGENTS.md (see BoostDefaultsTest). These
        // fixtures were written for the CLAUDE.md layout, so pin it back after boot; the AGENTS.md
        // layout has its own tests, which set it explicitly.
        config(['boost.agents.claude_code.guidelines_path' => 'CLAUDE.md']);
        $this->fakeProject = $dir;

        return $dir;
    }

    /**
     * Copy the packaged skills into .claude/skills/ the way boost:update would, so a
     * fixture testing the guidelines half is not also failing the skills half.
     *
     * @return array<string, string> skill name => the installed SKILL.md path
     */
    protected function installSkills(string $dir, ?string $contents = null): array
    {
        $installed = [];

        foreach (glob(dirname(__DIR__).'/resources/boost/skills/*', GLOB_ONLYDIR) ?: [] as $source) {
            $name = basename($source);
            $target = $dir.'/.claude/skills/'.$name;

            is_dir($target) || mkdir($target, 0755, true);
            file_put_contents($target.'/SKILL.md', $contents ?? file_get_contents($source.'/SKILL.md'));

            $installed[$name] = $target.'/SKILL.md';
        }

        return $installed;
    }

    /**
     * Copy the packaged task agents, their rules and the push block into .claude/ the way
     * playbook:sync would, so a fixture testing another half of playbook:check is not also
     * failing this one.
     *
     * @param  string|null  $contents  replaces the bytes of every file written, to fake drift
     * @return array<string, string> filename => the installed path
     */
    protected function installAgents(string $dir, ?string $contents = null): array
    {
        $installed = [];

        foreach (['agents' => '.claude/agents/playbook', 'rules' => '.claude/rules/playbook'] as $kind => $relative) {
            foreach (glob(dirname(__DIR__).'/resources/claude/'.$kind.'/*.md') ?: [] as $source) {
                $target = $dir.'/'.$relative.'/'.basename($source);

                is_dir(dirname($target)) || mkdir(dirname($target), 0755, true);
                file_put_contents($target, $contents ?? file_get_contents($source));

                $installed[basename($source)] = $target;
            }
        }

        $this->installPushBlock($dir);

        return $installed;
    }

    protected function installPushBlock(string $dir): void
    {
        is_dir($dir.'/.claude/hooks/playbook') || mkdir($dir.'/.claude/hooks/playbook', 0755, true);
        copy(dirname(__DIR__).'/resources/claude/hooks/block-push.sh', $dir.'/'.HookSettings::SCRIPT);

        file_put_contents($dir.'/'.HookSettings::PATH, json_encode(['hooks' => ['PreToolUse' => [
            ['matcher' => 'Bash', 'hooks' => [['type' => 'command', 'command' => HookSettings::COMMAND]]],
        ]]], JSON_PRETTY_PRINT));
    }

    /**
     * The guideline text as Boost renders it — not the raw blade file, which differs.
     * Call after fakeProject(), since composition reads base_path().
     */
    protected function renderedGuidelines(): string
    {
        return $this->app->make(GuidelineComposer::class)
            ->config(new GuidelineConfig)
            ->guidelines()
            ->filter(fn (mixed $g, string $key): bool => str_starts_with($key, 'jiannius/playbook'))
            ->map(fn (mixed $g): string => trim((string) ($g['content'] ?? '')))
            ->implode("\n\n");
    }
}
