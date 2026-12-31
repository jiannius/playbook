<?php

declare(strict_types=1);

use Jiannius\Playbook\Support\Repo;
use Symfony\Component\Process\Process;

/**
 * The real chain, in a subprocess: `vendor/bin/testbench` defining TESTBENCH_CORE, Boost's own
 * writers, and the project-manager fix in the provider. The in-process tests fake all three.
 *
 * Everything runs in a private copy of Testbench's skeleton. The shared one under
 * vendor/orchestra/testbench-core/laravel belongs to every run in this checkout, and a Testbench
 * command run from a foreign working path re-points its vendor symlink, so this test never
 * touches it, and proves it did not.
 */

/** @return array{package: string, skeleton: string} */
function packageFixture(): array
{
    $repo = dirname(__DIR__, 2);
    $package = sys_get_temp_dir().'/playbook-e2e-'.bin2hex(random_bytes(6));
    $skeleton = $package.'/skeleton';

    mkdir($package.'/vendor/jiannius', 0755, true);

    // The fixture's vendor/ is this repo's, entry by entry, plus playbook itself as a dependency.
    foreach (scandir($repo.'/vendor') ?: [] as $entry) {
        if (! in_array($entry, ['.', '..', 'bin'], true)) {
            symlink($repo.'/vendor/'.$entry, $package.'/vendor/'.$entry);
        }
    }

    symlink($repo, $package.'/vendor/jiannius/playbook');

    exec('cp -R '.escapeshellarg($repo.'/vendor/orchestra/testbench-core/laravel').' '.escapeshellarg($skeleton));
    exec('rm -rf '.escapeshellarg($skeleton.'/bootstrap/cache').'/*.php');

    file_put_contents($package.'/testbench.yaml', "laravel: {$skeleton}\nproviders:\n  - Jiannius\\Playbook\\PlaybookServiceProvider\n");
    file_put_contents($package.'/composer.json', json_encode(['name' => 'fixture/package', 'require-dev' => ['jiannius/playbook' => '*']]));
    file_put_contents($package.'/composer.lock', json_encode(['packages' => [], 'packages-dev' => [['name' => 'jiannius/playbook', 'version' => 'dev-main']]]));
    file_put_contents($package.'/CLAUDE.md', "@AGENTS.md\n");
    file_put_contents($package.'/boost.json', json_encode([
        'agents' => ['claude_code'],
        'cloud' => false,
        'guidelines' => true,
        'packages' => ['jiannius/playbook'],
        'skills' => ['jiannius-dev', 'jiannius-qa-tester', 'jiannius-ui-review', 'jiannius-use-cases', 'jiannius-wrap-up'],
    ], JSON_PRETTY_PRINT));

    // Left by an earlier install that predates the skip lists.
    mkdir($package.'/.claude/agents/playbook', 0755, true);
    file_put_contents($package.'/.claude/agents/playbook/qa-tester.md', "An agent a package no longer gets.\n");

    return ['package' => $package, 'skeleton' => $skeleton];
}

/** Run `vendor/bin/testbench <args>` from the fixture, as a person in the package root would. */
function testbench(string $package, string ...$args): Process
{
    $process = new Process([PHP_BINARY, dirname(__DIR__, 2).'/vendor/bin/testbench', ...$args], $package);
    $process->setTimeout(120)->run();

    return $process;
}

/** What the shared skeleton's vendor link points at, or null when it is not a link. */
function sharedSkeletonVendor(): ?string
{
    $link = dirname(__DIR__, 2).'/vendor/orchestra/testbench-core/laravel/vendor';

    return is_link($link) ? readlink($link) : null;
}

it('writes the whole install to the package root and nothing to any skeleton', function () {
    $shared = dirname(__DIR__, 2).'/vendor/orchestra/testbench-core/laravel';
    $vendorLink = sharedSkeletonVendor();

    $package = null;

    try {
        ['package' => $package, 'skeleton' => $skeleton] = packageFixture();

        $update = testbench($package, 'boost:update', '--no-interaction');

        expect($update->getExitCode())->toBe(0, $update->getOutput().$update->getErrorOutput());

        // Boost's half: guidelines and skills, discovered through the project-manager fix.
        expect(file_get_contents($package.'/AGENTS.md'))->toContain('<laravel-boost-guidelines>')->toContain('Jiannius')
            ->and(json_decode((string) file_get_contents($package.'/boost.json'), true)['packages'])->toBe(['jiannius/playbook']);

        // playbook's half, minus what a package skips.
        expect(array_map('basename', glob($package.'/.claude/agents/playbook/*.md')))->toBe([
            'architect.md', 'auditor.md', 'debugger.md', 'dependency-updater.md', 'plan-executor.md', 'pr-fixer.md', 'pr-reviewer.md',
        ])->and(glob($package.'/.claude/rules/playbook/*.md'))->toHaveCount(3)
            ->and(array_map('basename', glob($package.'/.claude/hooks/playbook/*')))->toBe(['block-push.sh'])
            ->and((string) file_get_contents($package.'/.claude/settings.json'))->toContain('.claude/hooks/playbook/block-push.sh');

        $skills = array_map('basename', glob($package.'/.claude/skills/jiannius-*', GLOB_ONLYDIR));

        expect($skills)->toBe(['jiannius-dev', 'jiannius-wrap-up'])
            ->and(json_decode((string) file_get_contents($package.'/boost.json'), true)['skills'])->not->toContain(...Repo::APP_ONLY_SKILLS);

        $check = testbench($package, 'playbook:check');

        expect($check->getExitCode())->toBe(0, $check->getOutput().$check->getErrorOutput());

        // Neither skeleton got anything.
        expect(is_dir($skeleton.'/.claude'))->toBeFalse()
            ->and(file_exists($skeleton.'/AGENTS.md'))->toBeFalse()
            ->and(file_exists($skeleton.'/boost.json'))->toBeFalse()
            ->and(is_dir($shared.'/.claude'))->toBeFalse()
            ->and(file_exists($shared.'/AGENTS.md'))->toBeFalse()
            ->and(file_exists($shared.'/boost.json'))->toBeFalse()
            ->and(sharedSkeletonVendor())->toBe($vendorLink);
    } finally {
        $package === null || exec('rm -rf '.escapeshellarg($package));
    }
})->skip(fn () => ! Repo::boostSupportsPackages(), 'package mode needs Boost 2.11');

it('refuses to sync from outside the package root, and writes nothing', function () {
    $vendorLink = sharedSkeletonVendor();
    $package = null;

    try {
        ['package' => $package] = packageFixture();

        $process = new Process([PHP_BINARY, dirname(__DIR__, 2).'/vendor/bin/testbench', 'playbook:sync'], sys_get_temp_dir(), ['TESTBENCH_WORKING_PATH' => $package]);
        $process->setTimeout(120)->run();

        expect($process->getExitCode())->toBe(2)
            ->and($process->getOutput().$process->getErrorOutput())->toContain('Run this from the package root')
            ->and(is_file($package.'/.claude/agents/playbook/architect.md'))->toBeFalse()
            ->and(sharedSkeletonVendor())->toBe($vendorLink);
    } finally {
        $package === null || exec('rm -rf '.escapeshellarg($package));
    }
})->skip(fn () => ! Repo::boostSupportsPackages(), 'package mode needs Boost 2.11');
