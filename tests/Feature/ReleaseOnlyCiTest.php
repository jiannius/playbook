<?php

declare(strict_types=1);

use Symfony\Component\Yaml\Yaml;

/**
 * GitHub Actions run only for release PRs. A pull request into dev is checked by a local run,
 * and a risky one also gets one GitHub run started by hand.
 *
 * The rule is written in several places that a repo reads separately, so each one is pinned here.
 */
function playbookText(string $path): string
{
    return (string) file_get_contents(dirname(__DIR__, 2).'/'.$path);
}

const RISKY_LIST = '`composer.lock`, `package-lock.json`, a migration, `config/`, a workflow under `.github/`, or the PHP or Node version';

dataset('self-check texts', [
    'the rule' => ['resources/claude/rules/self-check.md'],
    'the jiannius-dev skill' => ['resources/boost/skills/jiannius-dev/SKILL.md'],
]);

/** Line wrapping is not part of the rule. */
function unwrapped(string $path): string
{
    return (string) preg_replace('/\s+/', ' ', playbookText($path));
}

it('checks a pull request into dev with a local run', function (string $path) {
    expect(unwrapped($path))
        ->toContain('no CI runs')
        ->toContain('clean checkout of the PR\'s final head')
        ->toContain('CI: none for PRs into dev — full suite green locally at `<sha>`, N tests');
})->with('self-check texts');

it('merges the latest dev into the branch before the final local run', function (string $path) {
    expect(unwrapped($path))->toContain('first merge the latest `dev` into the branch and push, so the review, the run gate and the local run all see what `dev` will become');
})->with('self-check texts');

it('gives a risky pull request into dev one GitHub run by hand', function (string $path) {
    expect(unwrapped($path))
        ->toContain(RISKY_LIST)
        ->toContain('gh workflow run tests.yml --ref <branch>')
        ->toContain('gh run watch <run-id> --exit-status')
        ->toContain('CI (by hand, risky PR) green at `<sha>`');
})->with('self-check texts');

it('takes the by-hand run id from the head being checked, never the newest on the branch', function (string $path) {
    expect(unwrapped($path))
        ->toContain('gh run list --workflow tests.yml --commit <sha> --event workflow_dispatch')
        ->toContain('full 40-character head SHA')
        ->not->toContain('--branch <branch> --event workflow_dispatch')
        ->toContain('CI by hand: not possible — <reason>');
})->with('self-check texts');

it('does not let the docs or config skip cover a risky pull request', function (string $path) {
    expect(unwrapped($path))->toContain('never covers a PR into `dev` that changes a file on the risky list');
})->with('self-check texts');

it('tells the reviewer what CI state to expect on a pull request into dev', function () {
    expect(unwrapped('resources/claude/agents/pr-reviewer.md'))
        ->toContain('none (PR into dev)')
        ->toContain(RISKY_LIST)
        ->toContain('--event workflow_dispatch');
});

it('states the trigger rule in the guidelines and the shared workflow', function () {
    $this->fakeProject(boostJson());

    expect($this->renderedGuidelines())
        ->toContain('Actions run only for release PRs')
        ->toContain('No triggers on `dev`, and no `schedule`');

    expect(playbookText('.github/workflows/laravel-ci.yml'))->toContain('# TRIGGERS.');
});

it('shows callers a tests.yml that never triggers on dev', function (string $path) {
    preg_match_all('/```yaml\n(.*?)```/s', playbookText($path), $blocks);

    // Only whole caller files. Other blocks on these pages are fragments that need not parse alone.
    $callers = array_values(array_map(
        fn (string $block) => Yaml::parse($block),
        array_filter($blocks[1], fn (string $block) => str_starts_with($block, "name: tests\n")),
    ));

    expect($callers)->not->toBeEmpty();

    foreach ($callers as $caller) {
        expect(array_keys($caller['on']))->toEqualCanonicalizing(['pull_request', 'push', 'workflow_dispatch']);
        expect($caller['on']['pull_request'])->toBe(['branches' => ['main']]);
        expect($caller['on']['push'])->toBe(['branches' => ['main']]);
    }
})->with(['docs/adopting.md', 'docs/playbook-install.md']);
