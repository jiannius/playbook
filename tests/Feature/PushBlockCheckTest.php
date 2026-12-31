<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Jiannius\Playbook\Agents\HookSettings;
use Jiannius\Playbook\Console\CheckCommand;

/**
 * The push block section of playbook:check. Each case starts from a repo where everything else
 * is current, so the exit code can only come from the push block.
 */

/** A repo where everything is current. */
function currentProject(): string
{
    $dir = test()->fakeProject(boostJson());
    agentsGuidelinesCurrent($dir, test()->renderedGuidelines());

    return $dir;
}

it('reports OK when the script and the settings entry are current', function () {
    currentProject();

    $this->artisan('playbook:check')->assertExitCode(CheckCommand::OK);
});

it('accepts what playbook:sync writes', function () {
    $dir = currentProject();
    exec('rm -rf '.escapeshellarg($dir.'/.claude/hooks').' '.escapeshellarg($dir.'/.claude/settings.json'));

    $this->artisan('playbook:check')->assertExitCode(CheckCommand::STALE);
    $this->artisan('playbook:sync')->assertExitCode(0);
    $this->artisan('playbook:check')->assertExitCode(CheckCommand::OK);
});

// One word from each message: the check's bullet list wraps at 80 columns.
it('reports STALE, and writes nothing', function (Closure $break, string $expected) {
    $dir = currentProject();
    $break($dir);
    $files = fn (): array => array_map(
        fn (string $path): string => (string) file_get_contents($path),
        array_filter([...glob($dir.'/.claude/hooks/playbook/*'), ...glob($dir.'/'.HookSettings::PATH)], 'is_file')
    );
    $before = $files();

    $this->artisan('playbook:check')
        ->assertExitCode(CheckCommand::STALE)
        ->expectsOutputToContain($expected);

    expect($files())->toBe($before);
})->with([
    'no script' => [fn (string $dir) => unlink($dir.'/'.HookSettings::SCRIPT), 'MISSING'],
    'an edited script' => [fn (string $dir) => file_put_contents($dir.'/'.HookSettings::SCRIPT, "exit 0\n"), 'differs'],
    'a symlinked script' => [function (string $dir) {
        unlink($dir.'/'.HookSettings::SCRIPT);
        symlink(dirname(__DIR__, 2).'/resources/claude/hooks/block-push.sh', $dir.'/'.HookSettings::SCRIPT);
    }, 'symlink'],
    'a file playbook does not ship' => [fn (string $dir) => file_put_contents($dir.'/.claude/hooks/playbook/old.sh', ''), 'RETIRED'],
    'no settings.json' => [fn (string $dir) => unlink($dir.'/'.HookSettings::PATH), 'missing or changed'],
    'no entry' => [fn (string $dir) => file_put_contents($dir.'/'.HookSettings::PATH, '{"model":"opus"}'), 'missing or changed'],
    'a changed entry' => [fn (string $dir) => file_put_contents(
        $dir.'/'.HookSettings::PATH,
        str_replace('could not run', 'did not run', (string) file_get_contents($dir.'/'.HookSettings::PATH))
    ), 'missing or changed'],
]);

it('reports BROKEN for a settings file that sync cannot fix', function (string $settings, string $expected) {
    $dir = currentProject();
    file_put_contents($dir.'/'.HookSettings::PATH, $settings);

    $this->artisan('playbook:check')
        ->assertExitCode(CheckCommand::BROKEN)
        ->expectsOutputToContain($expected);

    expect(file_get_contents($dir.'/'.HookSettings::PATH))->toBe($settings);
})->with([
    'invalid JSON' => ['{', 'valid JSON'],
    'not an object' => ['[]', 'object'],
    'hooks of the wrong type' => ['{"hooks":[]}', 'object'],
    'PreToolUse of the wrong type' => ['{"hooks":{"PreToolUse":{}}}', 'list'],
]);

it('reports BROKEN for a symlinked settings.json, even one that holds the hook', function () {
    $dir = currentProject();
    rename($dir.'/'.HookSettings::PATH, $dir.'/elsewhere.json');
    symlink($dir.'/elsewhere.json', $dir.'/'.HookSettings::PATH);

    $this->artisan('playbook:check')
        ->assertExitCode(CheckCommand::BROKEN)
        ->expectsOutputToContain('symlink');
});

it('reports BROKEN when the script or settings.json is gitignored and untracked', function (string $ignored) {
    $dir = currentProject();
    agentsGit($dir, 'init -q');
    file_put_contents($dir.'/.gitignore', $ignored."\n");

    $this->artisan('playbook:check')
        ->assertExitCode(CheckCommand::BROKEN)
        ->expectsOutputToContain('gitignored and untracked');

    agentsGit($dir, 'add -f .claude');

    $this->artisan('playbook:check')->assertExitCode(CheckCommand::OK);
})->with(['/.claude/hooks', '/.claude/settings.json']);

it('still demands the push block when the task agents are disabled', function () {
    $dir = currentProject();
    exec('rm -rf '.escapeshellarg($dir.'/.claude/agents').' '.escapeshellarg($dir.'/.claude/rules').' '.escapeshellarg($dir.'/.claude/hooks'));
    config(['playbook.agents.enabled' => false]);

    $this->artisan('playbook:check')
        ->assertExitCode(CheckCommand::STALE)
        ->expectsOutputToContain('block-push.sh is not installed');
});

it('skips the push block when Claude Code is not enabled', function () {
    $this->fakeProject(boostJson(['agents' => ['codex']]), installAgents: false);

    Artisan::call('playbook:check');

    expect(Artisan::output())->toContain('Push block')->toContain('skipped')->not->toContain('block-push.sh');
});

it('names the push block in the fix line', function () {
    $dir = currentProject();
    unlink($dir.'/'.HookSettings::SCRIPT);

    Artisan::call('playbook:check');

    expect(preg_replace('/\s+/', ' ', Artisan::output()))->toContain('.claude/hooks/ and .claude/settings.json');
});
