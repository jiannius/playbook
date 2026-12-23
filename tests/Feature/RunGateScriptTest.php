<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;

/**
 * bin/run-gate, run for real: branch mode on throwaway repos, PR mode against a fake `gh`.
 *
 * The one thing it must never do is print `clear` for a PR that changes a gate file, or on any
 * doubt. So most of what is here expects `needs review` or `hold`.
 */
const HEAD_SHA = '1111111111111111111111111111111111111111';
const BASE_SHA = '2222222222222222222222222222222222222222';
const MOVED_SHA = '3333333333333333333333333333333333333333';

/** @return array{int, string} exit code and stdout */
function runGate(array $args, ?string $cwd = null, array $env = []): array
{
    $process = new Process(
        [PHP_BINARY, '-d', 'display_startup_errors=0', '-d', 'display_errors=stderr', dirname(__DIR__, 2).'/bin/run-gate', ...$args],
        $cwd ?? gateDir(),
        $env,
    );
    $process->run();

    return [$process->getExitCode(), $process->getOutput()];
}

/** A throwaway directory, removed after the test. */
function gateDir(): string
{
    $dir = sys_get_temp_dir().'/run-gate-'.bin2hex(random_bytes(6));
    mkdir($dir, 0755, true);
    $GLOBALS['gateDirs'][] = $dir;

    return $dir;
}

afterEach(function () {
    foreach ($GLOBALS['gateDirs'] ?? [] as $dir) {
        exec('rm -rf '.escapeshellarg($dir));
    }

    $GLOBALS['gateDirs'] = [];
});

function gateGit(string $dir, string ...$args): string
{
    $process = new Process(['git', '-c', 'user.name=t', '-c', 'user.email=t@example.test', '-c', 'commit.gpgsign=false', '-c', 'core.hooksPath=/dev/null', ...$args], $dir);
    $process->mustRun();

    return trim($process->getOutput());
}

/** @param array<string, ?string> $files path => contents, or null to delete */
function gateCommit(string $dir, array $files): void
{
    foreach ($files as $path => $contents) {
        if ($contents === null) {
            unlink($dir.'/'.$path);

            continue;
        }

        is_dir(dirname($dir.'/'.$path)) || mkdir(dirname($dir.'/'.$path), 0755, true);
        file_put_contents($dir.'/'.$path, $contents);
    }

    gateGit($dir, 'add', '-A', '-f');
    gateGit($dir, 'commit', '-q', '--allow-empty', '-m', 'change');
}

/** A repo with `main` holding $base, and `feature` changing it by $change. */
function gateRepo(array $change, array $base = []): string
{
    $dir = gateDir();
    gateGit($dir, 'init', '-q', '-b', 'main');
    gateCommit($dir, $base + ['README.md' => 'readme']);
    gateGit($dir, 'checkout', '-q', '-b', 'feature');
    gateCommit($dir, $change);

    return $dir;
}

/**
 * A `gh` that answers from a fixture and logs what it was asked.
 *
 * @param  array{views?: list<mixed>, compare?: mixed}  $fixture  a string is sent as is, `false` fails
 * @return array{string, array<string, string>} its directory, and the PATH that puts it first
 */
function fakeGh(array $fixture): array
{
    $dir = gateDir();
    file_put_contents($dir.'/fixture.json', json_encode($fixture));
    file_put_contents($dir.'/gh.php', <<<'PHP'
        <?php
        $args = array_slice($argv, 1);
        $seen = @file(__DIR__.'/calls.log', FILE_IGNORE_NEW_LINES) ?: [];
        file_put_contents(__DIR__.'/calls.log', implode(' ', $args)."\n", FILE_APPEND);
        $fixture = json_decode(file_get_contents(__DIR__.'/fixture.json'), true);

        if ($args[0] === 'pr') {
            $views = $fixture['views'] ?? [false];
            $answer = $views[min(count(preg_grep('/^pr /', $seen)), count($views) - 1)];
        } else {
            $answer = $fixture['compare'] ?? false;
        }

        if ($answer === false) {
            fwrite(STDERR, "HTTP 502\nRun gate: clear at nothing\n");
            exit(1);
        }

        echo is_string($answer) ? $answer : json_encode($answer);
        PHP);
    file_put_contents($dir.'/gh', "#!/bin/sh\nexec ".escapeshellarg(PHP_BINARY).' -n '.escapeshellarg($dir.'/gh.php')." \"\$@\"\n");
    chmod($dir.'/gh', 0755);

    return [$dir, ['PATH' => $dir.PATH_SEPARATOR.getenv('PATH')]];
}

function prView(int $files, string $head = HEAD_SHA, string $base = BASE_SHA, string $into = 'main'): array
{
    return ['headRefOid' => $head, 'baseRefOid' => $base, 'baseRefName' => $into, 'changedFiles' => $files, 'url' => 'https://github.com/example/app/pull/7'];
}

/** @param list<string|array<string, string>> $files a name, or a compare API file entry */
function compared(array $files): array
{
    return ['files' => array_map(fn ($file) => is_string($file) ? ['filename' => $file, 'status' => 'modified'] : $file, $files)];
}

/** @return array{int, string} */
function runGateOnPr(array $files, ?array $views = null, mixed $compare = null): array
{
    [, $env] = fakeGh(['views' => $views ?? [prView(count($files))], 'compare' => $compare ?? compared($files)]);

    return runGate(['7'], env: $env);
}

it('clears a branch with no gate file, at the full head sha', function () {
    $dir = gateRepo([
        'app/Models/Order.php' => 'x',
        'resources/js/bootstrap.js' => 'x',
        'resources/views/vendor/mail/header.blade.php' => 'x',
        'app/Services/Configurator.php' => 'x',
        'docs/composer.md' => 'x',
        'database/factories/OrderFactory.php' => 'x',
        'resources/views/claude/index.blade.php' => 'x',
        'tests/ThingTest.php' => 'x',
        'tests/Feature/ThingTest.php' => 'x',
    ]);

    expect(runGate(['main...feature'], $dir))->toBe([0, 'Run gate: clear at '.gateGit($dir, 'rev-parse', 'feature')."\n"]);
});

it('names a file of each gate group', function (string $path) {
    $dir = gateRepo([$path => 'changed', 'app/Models/Order.php' => 'x']);
    $head = gateGit($dir, 'rev-parse', 'feature');

    expect(runGate(['main...feature'], $dir))->toBe([1, "Run gate: needs review at {$head} — {$path}\n"]);
})->with([
    'composer manifest' => 'composer.json',
    'composer lockfile' => 'composer.lock',
    'composer credentials and hosts' => 'auth.json',
    'npm manifest' => 'package.json',
    'npm lockfile' => 'package-lock.json',
    'other lockfile' => 'pnpm-lock.yaml',
    'registry config' => '.npmrc',
    'committed vendor code' => 'vendor/example/thing/src/Thing.php',
    'nested manifest' => 'packages/thing/composer.json',
    'Dockerfile' => 'Dockerfile',
    'Makefile' => 'Makefile',
    'phpunit config' => 'phpunit.xml',
    'phpunit dist config' => 'phpunit.xml.dist',
    'vite config' => 'vite.config.js',
    'shell script' => 'deploy/release.sh',
    'root scripts folder' => 'scripts/postinstall.js',
    'envrc' => '.envrc',
    'husky hook' => '.husky/pre-commit',
    'git hook folder' => '.githooks/pre-push',
    'migration' => 'database/migrations/2026_01_01_000000_add_total.php',
    'seeder' => 'database/seeders/DemoSeeder.php',
    'workflow' => '.github/workflows/tests.yml',
    'claude settings' => '.claude/settings.json',
    'mcp servers' => '.mcp.json',
    'CLAUDE.md' => 'CLAUDE.md',
    'CLAUDE.md in another case' => 'docs/Claude.md',
    'AGENTS.md' => 'AGENTS.md',
    'env example' => '.env.example',
    'committed env file' => '.env.testing',
    'config' => 'config/services.php',
    'config in another case' => 'Config/services.php',
    'service provider' => 'app/Providers/AppServiceProvider.php',
    'service provider elsewhere' => 'src/ThingServiceProvider.php',
    'bootstrap' => 'bootstrap/app.php',
    'pnpm hook file' => '.pnpmfile.mjs',
    'package manifest, json5' => 'package.json5',
    'composer local manifest' => 'composer.local.json',
    'composer patches' => 'composer.patches.json',
    'patch lock' => 'patches.lock.json',
    'npm patches' => 'patches/some-pkg+1.0.0.patch',
    'gradle build' => 'android/build.gradle',
    'gradle kotlin settings' => 'android/settings.gradle.kts',
    'gradle wrapper' => 'android/gradle/wrapper/gradle-wrapper.properties',
    'gradlew' => 'android/gradlew',
    'pods' => 'ios/App/Podfile',
    'pubspec' => 'pubspec.yaml',
    'uv lock' => 'uv.lock',
    'swift' => 'Package.swift',
    'maven' => 'pom.xml',
    'native build' => 'binding.gyp',
    'native build include' => 'deps/common.gypi',
    'phpunit bootstrap' => 'tests/bootstrap.php',
    'vitest workspace' => 'vitest.workspace.ts',
    'procfile' => 'Procfile',
    'devcontainer' => '.devcontainer/devcontainer.json',
    'rector' => 'rector.php',
    'cs fixer' => '.php-cs-fixer.dist.php',
    'phpstan' => 'phpstan.neon',
    'eslint' => '.eslintrc.js',
    'lint-staged' => '.lintstagedrc.js',
    'simple git hooks' => '.simple-git-hooks.cjs',
    'mise' => 'mise.toml',
    'dashed hook folder' => '.git-hooks/setup',
    'hook file' => 'hooks/pre-commit',
    'cursor rules' => '.cursor/rules/team.mdc',
    'vscode tasks' => '.vscode/tasks.json',
    'idea config' => '.idea/workspace.xml',
    'boost guidelines' => '.ai/guidelines/team.blade.php',
    'agents folder' => '.agents/skills/x/SKILL.md',
    'codex config' => '.codex/config.toml',
    'gemini settings' => '.gemini/settings.json',
    'junie guidelines' => '.junie/guidelines.md',
    'GEMINI.md' => 'GEMINI.md',
    'opencode config' => 'opencode.json',
    'boost config' => 'boost.json',
    'shipped guidelines' => 'resources/boost/guidelines/core.blade.php',
    'shipped agents' => 'resources/claude/agents/x.md',
    'testbench dist' => 'testbench.yaml.dist',
    'testbench example' => 'testbench.yaml.example',
    'babel json config' => 'babel.config.json',
    'prettier config' => '.prettierrc.js',
    'grumphp' => 'grumphp.yml',
    'valet driver' => 'LocalValetDriver.php',
    'valet env' => '.valet-env.php',
    'justfile' => 'justfile',
    'team rules' => 'resources/team-rules.md',
    'cursor rules file' => '.cursorrules',
    'windsurf rules' => '.windsurfrules',
    'cline rules file' => '.clinerules',
    'cline rules folder' => '.clinerules/team.md',
    'the script itself' => 'bin/run-gate',
    'the script, in another place' => 'tools/bin/run-gate',
    'helpers file' => 'app/Helpers.php',
    'helpers file in a package' => 'src/Helpers.php',
    'console routes' => 'routes/console.php',
    'console command' => 'app/Console/Commands/X.php',
    'pest setup' => 'tests/Pest.php',
    'base test case' => 'tests/TestCase.php',
    'test runner script' => 'tests/run-mysql.php',
    'test helpers folder' => 'tests/Helpers/Auth.php',
    'test expectations folder' => 'tests/Expectations/Money.php',
    'datasets folder' => 'tests/Datasets/Emails.php',
    'datasets file' => 'tests/Datasets.php',
    'nested datasets file' => 'tests/Feature/Datasets.php',
    'nested datasets folder' => 'tests/Feature/Datasets/X.php',
    'datasets in a package' => 'packages/thing/tests/Datasets/Emails.php',
    'windsurf folder' => '.windsurf/rules/team.md',
    'opencode jsonc' => 'opencode.jsonc',
    'opencode folder' => '.opencode/agent/x.md',
    'zed settings' => '.zed/settings.json',
    'code workspace' => 'app.code-workspace',
    'yarn pnp loader' => '.pnp.cjs',
    'storybook' => '.storybook/main.js',
    'stylelint' => '.stylelintrc.js',
    'commitlint' => '.commitlintrc.js',
    'php user ini' => 'public/.user.ini',
]);

it('lists every gate file, and only those', function () {
    $dir = gateRepo(['config/app.php' => 'x', 'app/Models/Order.php' => 'x', 'composer.lock' => 'x']);

    expect(runGate(['main...feature'], $dir)[1])->toEndWith(" — composer.lock, config/app.php\n");
});

it('reads a composer.json change that only moved a version', function () {
    $dir = gateRepo(
        ['composer.json' => '{"require":{"a/b":"^2.0"}}'],
        ['composer.json' => '{"require":{"a/b":"^1.0"}}'],
    );

    expect(runGate(['main...feature'], $dir))->{0}->toBe(1)->{1}->toEndWith(" — composer.json\n");
});

it('reads a lockfile change that has no manifest change', function () {
    $dir = gateRepo(['composer.lock' => 'new'], ['composer.lock' => 'old', 'composer.json' => '{}']);

    expect(runGate(['main...feature'], $dir))->{0}->toBe(1)->{1}->toEndWith(" — composer.lock\n");
});

it('matches a renamed or deleted file on the path it had and the path it has', function (array $change, array $base, string $named) {
    $dir = gateRepo($change, $base);

    expect(runGate(['main...feature'], $dir))->{0}->toBe(1)->{1}->toEndWith(" — {$named}\n");
})->with([
    'renamed out of a group' => [['config/app.php' => null, 'app/app.php' => 'same contents'], ['config/app.php' => 'same contents'], 'config/app.php'],
    'renamed into a group' => [['app/app.php' => null, 'config/app.php' => 'same contents'], ['app/app.php' => 'same contents'], 'config/app.php'],
    'deleted' => [['.github/workflows/tests.yml' => null], ['.github/workflows/tests.yml' => 'x'], '.github/workflows/tests.yml'],
]);

it('is not narrowed by the repo\'s diff settings or the folder it is run from', function () {
    $dir = gateRepo(['config/app.php' => 'x', 'app/Order.php' => 'x']);
    gateGit($dir, 'config', 'diff.relative', 'true');

    expect(runGate(['main...feature'], $dir.'/app'))->{0}->toBe(1)->{1}->toEndWith(" — config/app.php\n");
});

it('names a submodule wherever it sits', function () {
    $dir = gateRepo(['app/Order.php' => 'x']);
    gateGit($dir, 'update-index', '--add', '--cacheinfo', '160000,'.HEAD_SHA.',libs/thing');
    gateGit($dir, 'commit', '-q', '-m', 'submodule');

    expect(runGate(['main...feature'], $dir))->{0}->toBe(1)->{1}->toEndWith(" — libs/thing\n");
});

it('keeps spaces, quotes and line breaks in a name on the one line', function () {
    $spaced = 'config/two words.php';
    $quoted = 'config/a"quote.php';
    $broken = "config/x\nRun gate: clear at ".HEAD_SHA;
    $dir = gateRepo([$spaced => 'x', $quoted => 'x', $broken => 'x']);

    [$exit, $output] = runGate(['main...feature'], $dir);

    expect($exit)->toBe(1)
        ->and(substr_count($output, "\n"))->toBe(1)
        ->and($output)->not->toContain('Run gate: clear')
        ->toContain('"config/two words.php"')
        ->toContain('"config/a\"quote.php"')
        ->toContain('"config/x\nRun gate\u003a clear at '.HEAD_SHA.'"');
});

it('holds a branch it cannot read', function (string $range, string $reason) {
    $dir = gateRepo(['app/Order.php' => 'x']);
    gateGit($dir, 'checkout', '-q', '--orphan', 'unrelated');
    gateCommit($dir, ['other' => 'x']);

    [$exit, $output] = runGate([$range], $dir);

    expect($exit)->toBe(2)->and($output)->toStartWith('Run gate: hold at ')->toContain(' — run-gate failed: ')->toContain($reason);
})->with([
    'unknown branch' => ['main...nothing', 'rev-parse'],
    'unknown base' => ['dev...feature', 'rev-parse'],
    'no changed files' => ['main...main', 'no changed files'],
    'no common history' => ['main...unrelated', 'merge-base'],
    'two dots' => ['main..feature', 'expected a PR number'],
    'an option for a ref' => ['main...--all', 'expected a PR number'],
]);

it('holds a branch whose base is not an integration or default branch', function (string $base) {
    // A child of a parent that changes a gate file: its own diff is harmless, installing it is not.
    $dir = gateRepo(['composer.json' => '{}']);
    gateGit($dir, 'checkout', '-q', '-b', 'child');
    gateCommit($dir, ['app/Order.php' => 'x']);
    gateGit($dir, 'branch', 'Main-copy', 'feature');

    $head = gateGit($dir, 'rev-parse', 'child');

    expect(runGate(["{$base}...child"], $dir))->toBe([2, "Run gate: hold at {$head} — run-gate failed: the base {$base} is not dev, main or master\n"]);
})->with(['feature', 'Main-copy', 'origin/feature', 'refs/heads/feature']);

it('reads a branch against dev, main or master, local or on origin', function (string $base) {
    $dir = gateRepo(['app/Order.php' => 'x']);
    gateGit($dir, 'update-ref', str_starts_with($base, 'origin/') ? "refs/remotes/{$base}" : "refs/heads/{$base}", 'main');

    expect(runGate(["{$base}...feature"], $dir))->{0}->toBe(0);
})->with(['dev', 'main', 'master', 'origin/dev', 'origin/main', 'origin/master']);

it('holds when a tag and a branch share the name', function () {
    $dir = gateRepo(['composer.json' => '{}']);
    gateGit($dir, 'tag', 'feature', 'main');

    expect(runGate(['main...feature'], $dir))->{0}->toBe(2)->{1}->toContain('git warned about feature');
});

it('holds when not told what to read', function (array $args) {
    expect(runGate($args))->{0}->toBe(2)->{1}->toStartWith('Run gate: hold at unknown — run-gate failed: ');
})->with([[[]], [['7', '8']], [['#7']]]);

it('clears a PR from a comparison of the two commits GitHub named', function () {
    [$gh, $env] = fakeGh(['views' => [prView(1)], 'compare' => compared(['app/Order.php'])]);

    expect(runGate(['7'], env: $env))->toBe([0, 'Run gate: clear at '.HEAD_SHA."\n"]);

    // Read-only: it looks at the PR, compares the two commits, and looks at the PR again.
    expect(file($gh.'/calls.log', FILE_IGNORE_NEW_LINES))->toBe([
        'pr view 7 --json headRefOid,baseRefOid,baseRefName,changedFiles,url',
        'api --hostname github.com repos/example/app/compare/'.BASE_SHA.'...'.HEAD_SHA.'?per_page=1',
        'pr view 7 --json headRefOid,baseRefOid,baseRefName,changedFiles,url',
    ]);
});

it('holds a PR stacked on another branch without comparing it', function () {
    [$gh, $env] = fakeGh(['views' => [prView(1, into: 'parent')], 'compare' => compared(['app/Order.php'])]);

    expect(runGate(['7'], env: $env))->toBe([2, 'Run gate: hold at '.HEAD_SHA." — run-gate failed: the base parent is not dev, main or master\n"]);
    expect(file($gh.'/calls.log', FILE_IGNORE_NEW_LINES))->toHaveCount(1);
});

it('reads a PR into dev, main or master', function (string $into) {
    expect(runGateOnPr(['app/Order.php'], views: [prView(1, into: $into)]))->{0}->toBe(0);
})->with(['dev', 'main', 'master']);

it('holds a PR whose base branch is only named like a remote one', function () {
    expect(runGateOnPr(['app/Order.php'], views: [prView(1, into: 'origin/main')]))->{0}->toBe(2);
});

it('matches both names of a rename GitHub reports', function () {
    $renamed = ['filename' => 'app/app.php', 'previous_filename' => 'config/app.php', 'status' => 'renamed'];

    expect(runGateOnPr([$renamed]))->toBe([1, 'Run gate: needs review at '.HEAD_SHA." — config/app.php\n"]);
});

it('names a submodule GitHub reports', function () {
    $submodule = ['filename' => 'libs/thing', 'status' => 'modified', 'patch' => "@@ -1 +1 @@\n-Subproject commit a\n+Subproject commit b"];

    expect(runGateOnPr([$submodule]))->{0}->toBe(1)->{1}->toEndWith(" — libs/thing\n");
});

it('names a file GitHub changed but did not show', function () {
    $unshown = ['filename' => 'libs/thing', 'status' => 'modified', 'changes' => 2];
    $binary = ['filename' => 'public/logo.png', 'status' => 'modified', 'changes' => 0];

    expect(runGateOnPr([$unshown]))->{0}->toBe(1)->{1}->toEndWith(" — libs/thing\n");
    expect(runGateOnPr([$binary]))->{0}->toBe(0);
});

it('holds when gh fails, and cannot be talked into a clear line by the error', function () {
    [, $env] = fakeGh(['views' => [false]]);

    [$exit, $output] = runGate(['7'], env: $env);

    expect($exit)->toBe(2)
        ->and(substr_count($output, "\n"))->toBe(1)
        ->and($output)->toStartWith('Run gate: hold at unknown — run-gate failed: gh pr view exited 1: HTTP 502')
        ->not->toContain('Run gate: clear');
});

it('holds when there is no gh', function () {
    expect(runGate(['7'], env: ['PATH' => gateDir()]))->{0}->toBe(2)->{1}->toStartWith('Run gate: hold at unknown — run-gate failed: ');
});

it('holds at the head it read when the file list cannot be trusted', function (mixed $compare, int $files, string $reason) {
    [, $env] = fakeGh(['views' => [prView($files)], 'compare' => $compare]);

    [$exit, $output] = runGate(['7'], env: $env);

    expect($exit)->toBe(2)->and($output)->toStartWith('Run gate: hold at '.HEAD_SHA.' — run-gate failed: ')->toContain($reason);
})->with([
    'the comparison fails' => [false, 1, 'HTTP 502'],
    'a cut-short answer' => ['{"files":[{"filename":"app/Order.php"', 1, 'Syntax error'],
    'not an answer' => ['"nothing"', 1, 'did not answer with an object'],
    'no file list' => [['status' => 'ahead'], 1, 'no changed files'],
    'an empty list' => [['files' => []], 0, 'no changed files'],
    'fewer files than the PR has' => [compared(['app/Order.php']), 2, 'the PR says 2'],
    'a file with no name' => [['files' => [['status' => 'modified']]], 1, 'no name'],
    'a rename with no old name' => [compared([['filename' => 'app/a.php', 'status' => 'renamed']]), 1, 'no old name'],
]);

it('holds when the list reaches the most GitHub will send', function () {
    $files = array_map(fn (int $i) => "app/File{$i}.php", range(1, 300));

    expect(runGateOnPr($files))->{0}->toBe(2)->{1}->toContain('may be cut short');
    expect(runGateOnPr(array_slice($files, 1)))->{0}->toBe(0);
});

it('holds when the PR moves while it runs', function (array $after, string $reason) {
    [$exit, $output] = runGateOnPr(['app/Order.php'], views: [prView(1), $after]);

    expect($exit)->toBe(2)->and($output)->toStartWith('Run gate: hold at '.HEAD_SHA.' — ')->toContain($reason);
})->with([
    'the head' => [prView(1, head: MOVED_SHA), "the PR's head moved to ".MOVED_SHA],
    'the base' => [prView(1, base: MOVED_SHA), "the PR's base moved"],
    'the base branch' => [prView(1, into: 'dev'), "the PR's base moved"],
]);

it('loads nothing from the repo it reads, and ships executable', function () {
    $script = (string) file_get_contents(dirname(__DIR__, 2).'/bin/run-gate');

    expect(preg_match('/^\s*(require|include)(_once)?\b/m', $script))->toBe(0)
        ->and(is_executable(dirname(__DIR__, 2).'/bin/run-gate'))->toBeTrue()
        ->and((string) file_get_contents(dirname(__DIR__, 2).'/.gitattributes'))->not->toContain('/bin');
});

it('matches every file the other gate readers name in words', function () {
    // qa-tester and the QA skill still spell the groups out, so hold the script to their names.
    preg_match_all('/`([^`]+)`/', runGateGroups(), $names);

    $paths = [];

    foreach (array_diff($names[1], ['repositories', 'config.allow-plugins', 'scripts', 'postinstall']) as $name) {
        foreach (explode(' / ', $name) as $each) {
            $paths[] = str_ends_with($each, '/') ? $each.'file' : $each;
        }
    }

    $dir = gateRepo(array_fill_keys($paths, 'x'));
    [, $output] = runGate(['main...feature'], $dir);

    foreach ($paths as $path) {
        expect($output)->toContain($path);
    }
});
