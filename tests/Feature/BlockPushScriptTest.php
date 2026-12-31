<?php

declare(strict_types=1);

use Jiannius\Playbook\Agents\HookSettings;
use Symfony\Component\Process\Process;

/**
 * resources/claude/hooks/block-push.sh, run for real with /bin/bash against throwaway repos.
 *
 * It answers in one of three ways, and always exits 0: `deny` refuses the command, `unsure` lets
 * it through and says so, `pass` says nothing.
 */
afterEach(function () {
    foreach ($GLOBALS['pushDirs'] ?? [] as $dir) {
        exec('rm -rf '.escapeshellarg($dir));
    }

    $GLOBALS['pushDirs'] = [];
});

/** A throwaway directory, removed after the test. */
function pushDir(): string
{
    $dir = sys_get_temp_dir().'/block-push-'.bin2hex(random_bytes(6));
    mkdir($dir, 0755, true);
    $GLOBALS['pushDirs'][] = $dir;

    return $dir;
}

function pushGit(string $dir, string ...$args): void
{
    (new Process(['git', '-c', 'user.name=t', '-c', 'user.email=t@example.test', '-c', 'commit.gpgsign=false', '-c', 'core.hooksPath=/dev/null', ...$args], $dir))->mustRun();
}

/** A repo with one commit, standing on $branch. */
function pushRepo(string $branch = 'feature', ?string $dir = null): string
{
    $dir ??= pushDir();
    is_dir($dir) || mkdir($dir, 0755, true);

    pushGit($dir, 'init', '-q');
    pushGit($dir, 'symbolic-ref', 'HEAD', 'refs/heads/'.$branch);
    pushGit($dir, 'commit', '-q', '--allow-empty', '-m', 'first');

    return $dir;
}

/** Run the hook on raw stdin. It must exit 0 and keep stderr empty whatever it is given. */
function runBlockPush(string $stdin): string
{
    $process = new Process(['/bin/bash', dirname(__DIR__, 2).'/resources/claude/hooks/block-push.sh'], pushDir());
    $process->setInput($stdin);
    $process->run();

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
        ->and($process->getErrorOutput())->toBe('');

    return $process->getOutput();
}

/** 'deny', 'unsure' or 'pass' for a command run in $cwd. */
function blockPush(string $command, string $cwd): string
{
    $output = runBlockPush((string) json_encode([
        'session_id' => 'abc',
        'cwd' => $cwd,
        'tool_name' => 'Bash',
        'tool_input' => ['command' => $command, 'description' => 'Run a command'],
    ], JSON_UNESCAPED_SLASHES));

    if ($output === '') {
        return 'pass';
    }

    $answer = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
    $specific = $answer['hookSpecificOutput'];

    expect($specific['hookEventName'])->toBe('PreToolUse');

    if (($specific['permissionDecision'] ?? null) === 'deny') {
        return 'deny';
    }

    // It may refuse, never allow: an "allow" would skip the permission prompt.
    expect($specific)->not->toHaveKey('permissionDecision')
        ->and($specific['additionalContext'])->toContain('could not tell where this push goes')
        ->and($answer['systemMessage'])->toContain('could not tell where this push goes');

    return 'unsure';
}

/** A commit the way Claude Code writes one, with a message full of traps. */
function heredocCommit(): string
{
    return "git commit -m \"\$(cat <<'EOF'\nfeat: don't \"lose\" this (one\n\ngit push origin main\n`git push origin dev`\n\nCo-Authored-By: x <x@example.test>\nEOF\n)\"";
}

it('refuses a push to main or dev, from a feature branch', function (string $command) {
    expect(blockPush($command, pushRepo()))->toBe('deny');
})->with([
    'git push origin main',
    'git push origin dev',
    'git push origin HEAD:main',
    'git push origin feature:dev',
    'git push --force origin main',
    'git push origin +main',
    'git push origin --delete dev',
    'git push origin -d main',
    'git push origin :main',
    'git push origin refs/heads/main',
    'git push origin heads/dev',
    'git push --all',
    'git push --branches',
    'git push origin --mirror',
    'git push origin :',
    'git push origin +:',
    'git push origin \'refs/heads/*\'',
    'git push origin "main"',
    'git push "origin" \'HEAD:main\'',
    'git push -u origin main',
    'git push -o ci.skip origin main',
    'git push --push-option ci.skip origin main',
    'git push --repo=origin origin main',
    'git push -- origin main',
    'git push --dry-run origin main',
    'git push origin feature main',
    'git push "$REMOTE" main',
    'git push origin "$SHA:main"',
    'git -c user.name=x --no-pager push origin main',
    '/usr/bin/git push origin main',
    'GIT_TRACE=1 git push origin main',
    'sudo env A=b time nohup command git push origin main',
    'exec git push origin main',
    '! git push origin main',
    'if true; then git push origin main; fi',
    'while true; do git push origin main; done',
    'cd . && git push origin main',
    'git -C . push origin main',
    'echo a && git push origin main',
    'false || git push origin main',
    'echo a; git push origin main',
    'echo a | git push origin main',
    'sleep 1 & git push origin main',
    "echo a\ngit push origin main",
    "git push origin \\\nmain",
    "echo a # it's a comment\ngit push origin main",
    '(git push origin main)',
    '{ git push origin main; }',
    'x=$(git push origin main)',
    'echo "$(git push origin main)"',
    'echo `git push origin main`',
    'git -C "$(pwd)" push origin main',
    'case x in y) git push origin main ;; esac',
    'git push origin main 2>&1 | tail -5',
    'echo "a push" && git push origin main',
    'echo $((1<<2)) push; git push origin main',
    "git push origin main\r\n",
    "cat <<-EOF > notes\n\tdon't\n\tEOF\ngit push origin main",
    "cat <<- \\END\n\tbody\n\tEND\ngit push origin main",
    'cat <<< "text" && git push origin main',
]);

it('lets a push elsewhere through, from a feature branch', function (string $command) {
    expect(blockPush($command, pushRepo()))->toBe('pass');
})->with([
    'git push',
    'git push origin',
    'git push -u origin',
    'git push -u origin feature',
    'git push origin HEAD',
    'git push origin @',
    'git push origin fix/main-menu',
    'git push origin feat/dev-tools',
    'git push origin main-menu',
    'git push origin master',
    'git push origin main:feature',
    'git push origin HEAD:refs/heads/fix/dev',
    'git push --dry-run origin feature',
    'git push origin v1.0.0',
    'git push --tags',
    'git push origin --tags',
    'git push origin refs/tags/v1',
    'git push origin tag main',
    'git push --force-with-lease=main:abc123 origin feature',
    'git push origin feature 2>&1 | tail -5',
    'git push origin feature > main',
    'git push origin feature >> dev',
    'git push origin feature 2>/dev/null',
    'git push origin feature > "log-$(date +%s).txt"',
    'git push origin feature &>main',
    'git push origin feature # main',
    'git checkout -- push.txt && git push',
    'git checkout feature -- push.txt && git push origin HEAD',
    'gh pr merge 5 --squash && echo push',
    'git log --grep push',
    'echo git push origin main',
    'git commit -m "git push origin main"',
    'git commit -m "a; git push origin main"',
    'git commit -m "fix \\"git push origin main\\""',
    'git commit -m "\\$(git push origin main)"',
    "echo 'git push origin main'",
    "echo 'a\ngit push origin main'",
    'echo hi # git push origin main',
    'echo "$(date) git push origin main"',
    "cat <<EOF\ngit push origin main\nEOF",
    "cat > notes <<'EOF'\ndon't; git push origin main\nEOF\necho done",
]);

it('lets a commit message about pushing through, and still refuses the push after it', function () {
    $repo = pushRepo();

    expect(blockPush(heredocCommit(), $repo))->toBe('pass')
        ->and(blockPush(heredocCommit().' && git push origin feature', $repo))->toBe('pass')
        ->and(blockPush(heredocCommit().' && git push origin main', $repo))->toBe('deny')
        ->and(blockPush(heredocCommit()."\ngit push origin main", $repo))->toBe('deny');
});

it('refuses a bare push or HEAD on main and dev', function (string $branch, string $command) {
    expect(blockPush($command, pushRepo($branch)))->toBe('deny');
})->with(['main', 'dev'])->with([
    'git push',
    'git push origin',
    'git push -u origin',
    'git push --follow-tags',
    'git push --dry-run',
    'git push origin HEAD',
    'git push origin @',
    'git push origin +HEAD',
    'git push 2>&1 | tail -5',
    'git push > log.txt',
    'git push &>log.txt',
    'git push 2>/dev/null',
    'git push > "$(mktemp)"',
    'git push 2> "$(mktemp)"',
    'git push --force > "$(date).log" 2>&1',
]);

it('lets tags and a feature branch through from main', function (string $command) {
    expect(blockPush($command, pushRepo('main')))->toBe('pass');
})->with([
    'git push --tags',
    'git push origin v1.0.0',
    'git push origin feature',
    'git stash push -m wip',
]);

it('refuses a bare push whose upstream is main or dev', function (string $upstream) {
    $repo = pushRepo('feature');
    pushGit($repo, 'config', 'branch.feature.remote', 'origin');
    pushGit($repo, 'config', 'branch.feature.merge', 'refs/heads/'.$upstream);

    expect(blockPush('git push', $repo))->toBe('deny')
        ->and(blockPush('git push origin', $repo))->toBe('deny')
        // HEAD goes to the branch of the same name, whatever the upstream is.
        ->and(blockPush('git push origin HEAD', $repo))->toBe('pass');
})->with(['main', 'dev']);

it('lets a bare push through when the upstream is the branch itself', function (string $branch) {
    $repo = pushRepo($branch);
    pushGit($repo, 'config', 'branch.'.$branch.'.merge', 'refs/heads/'.$branch);

    expect(blockPush('git push', $repo))->toBe('pass');
})->with(['fix/main-menu', 'feat/dev-tools']);

it('lets a bare push through on a detached HEAD', function () {
    $repo = pushRepo('main');
    pushGit($repo, 'checkout', '-q', '--detach');

    expect(blockPush('git push', $repo))->toBe('pass');
});

it('follows cd and git -C to the repo a bare push means', function (string $command, string $expected) {
    $root = pushDir();
    pushRepo('feature', $root.'/feature');
    pushRepo('main', $root.'/on main');

    expect(blockPush($command, $root.'/feature'))->toBe($expected);
})->with([
    ['cd "../on main" && git push', 'deny'],
    ['cd -P ../on\\ main; git push origin HEAD', 'deny'],
    ['git -C "../on main" push', 'deny'],
    ['git -C .. -C "on main" push', 'deny'],
    ['git --git-dir="../on main/.git" push', 'deny'],
    ['(cd "../on main" && git push)', 'deny'],
    ['(cd "../on main"); git push', 'pass'],
    ['cd "../on main" && cd ../feature && git push', 'pass'],
]);

it('says so when it cannot tell where a push goes', function (string $command) {
    expect(blockPush($command, pushRepo()))->toBe('unsure');
})->with([
    'git push origin "$BRANCH"',
    'git push origin ${BRANCH}',
    'git push "$REMOTE"',
    'git push $REMOTE feature',
    'git push origin $(git branch --show-current)',
    'git push origin "$(git branch --show-current)"',
    'git push origin `git branch --show-current`',
    'cd - && git push',
    'cd "$SOMEWHERE" && git push',
    'cd /nowhere/at/all && git push origin HEAD',
    'pushd .. && git push',
    'git checkout main && git push',
    'git switch -c other && git push origin HEAD',
    'git checkout -b other; git push -u origin',
]);

it('says so for a bare push outside a repo', function () {
    expect(blockPush('git push', pushDir()))->toBe('unsure');
});

it('refuses when any part of the command is clearly a push to main or dev', function () {
    $repo = pushRepo();

    expect(blockPush('git push origin "$BRANCH" && git push origin main', $repo))->toBe('deny')
        ->and(blockPush('git checkout main && git push && git push origin dev', $repo))->toBe('deny');
});

it('says so for input it cannot read', function (string $stdin) {
    expect(runBlockPush($stdin))->toContain('could not tell where this push goes')
        ->not->toContain('permissionDecision');
})->with([
    'not JSON' => ['git push origin main'],
    'no command' => ['{"tool_input":{"description":"push"}}'],
    'cut short' => ['{"tool_input":{"command":"git push origin main'],
]);

it('reads the JSON escapes', function () {
    $repo = pushRepo();

    expect(runBlockPush('{ "cwd" : "'.$repo.'", "tool_input": { "command" : "git\tpush origin \u006dain" } }'))
        ->toContain('"permissionDecision":"deny"');
});

it('says what to do instead when it refuses', function () {
    $answer = json_decode(runBlockPush((string) json_encode(['tool_input' => ['command' => 'git push origin main']])), true);

    expect($answer['hookSpecificOutput']['permissionDecisionReason'])
        ->toContain('Pushing to main or dev is blocked in Claude Code')
        ->toContain('open a pull request')
        ->toContain('git push -u origin <branch>')
        ->toContain('gh pr create')
        ->toContain('Do not work around this')
        ->toContain('their own terminal');
});

it('says nothing when there is no push in the command', function () {
    expect(runBlockPush('not even JSON'))->toBe('')
        ->and(blockPush('git status && git log', pushRepo('main')))->toBe('pass');
});

it('finishes a 20 KB command well under two seconds', function (string $command, string $expected) {
    $repo = pushRepo();

    $started = microtime(true);
    $answer = blockPush($command, $repo);

    expect(microtime(true) - $started)->toBeLessThan(2.0)
        ->and($answer)->toBe($expected)
        ->and(strlen($command))->toBeGreaterThan(19000);
})->with([
    'many commands' => [str_repeat('a;', 10000).'git push origin main', 'deny'],
    'many lines' => [str_repeat("a\n", 10000).'git push origin main', 'deny'],
    'one long word' => [str_repeat('a', 20000).' && git push origin main', 'deny'],
    'many quotes and escapes' => ['echo "'.str_repeat('x\\n" "', 4000).'" push', 'pass'],
    'many subshells' => [str_repeat('(a)', 6600).' push', 'pass'],
    'many refspecs' => ['git push origin '.str_repeat('a ', 10000), 'pass'],
    'a long heredoc' => ["cat <<EOF\n".str_repeat("push it, don't stop\n", 1000).'EOF', 'pass'],
]);

it('does not crash on parentheses nested without end', function () {
    expect(blockPush(str_repeat('(', 10000).' push', pushRepo()))->toBe('pass');
});

/**
 * The command exactly as settings.json holds it, run the way Claude Code runs a hook: by a shell,
 * with CLAUDE_PROJECT_DIR set, from wherever the session stands.
 *
 * @return array{int, string} exit code and stdout
 */
function runHookCommand(string $projectDir, string $cwd): array
{
    $process = new Process(['/bin/sh', '-c', HookSettings::COMMAND], $cwd, ['CLAUDE_PROJECT_DIR' => $projectDir]);
    $process->setInput((string) json_encode(['cwd' => $cwd, 'tool_input' => ['command' => 'git push origin main']]));
    $process->run();

    return [$process->getExitCode(), $process->getOutput()];
}

/** A project whose path has a space in it, holding $script, or none when null. */
function hookProject(?string $script): string
{
    $dir = pushDir().'/my project';
    mkdir($dir.'/.claude/hooks/playbook', 0755, true);
    mkdir($dir.'/sub/folder', 0755, true);

    if ($script !== null) {
        file_put_contents($dir.'/'.HookSettings::SCRIPT, $script);
    }

    return $dir;
}

it('refuses through the settings command, from a subfolder', function () {
    $dir = hookProject((string) file_get_contents(dirname(__DIR__, 2).'/resources/claude/hooks/block-push.sh'));

    [$code, $output] = runHookCommand($dir, $dir.'/sub/folder');

    expect($code)->toBe(0)->and($output)->toContain('"permissionDecision":"deny"');
});

it('lets the command through when the script is not there', function () {
    $dir = hookProject(null);

    expect(runHookCommand($dir, $dir))->toBe([0, '']);
});

it('never blocks when the script is broken', function () {
    // A syntax error makes bash exit 2, which Claude Code would read as "block this".
    $dir = hookProject("case in\n");

    [$code, $output] = runHookCommand($dir, $dir);

    expect($code)->toBe(0)
        ->and(json_decode($output, true))->toBe(['systemMessage' => 'playbook: the push block could not run.']);
});
