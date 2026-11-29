<?php

declare(strict_types=1);

use Jiannius\Playbook\Agents\AgentCatalog;
use Jiannius\Playbook\Console\CheckCommand;

/**
 * The always-on rule that tells Claude Code every pull request carries a self-check.
 *
 * The self-check is also written out in the jiannius-dev skill, but a skill only helps when it
 * loads. The rule is loaded in every session, so it travels the same road as the routing rule:
 * written by playbook:sync into a managed directory, and verified by playbook:check.
 */
function selfCheckRulePath(): string
{
    return dirname(__DIR__, 2).'/resources/claude/rules/self-check.md';
}

it('is shipped with the rules', function () {
    expect(AgentCatalog::rules())->toHaveKey('self-check.md');
    expect(AgentCatalog::rules()['self-check.md'])->toBe(selfCheckRulePath());
});

it('names the steps of the self-check', function () {
    $rule = (string) file_get_contents(selfCheckRulePath());

    expect($rule)
        ->toContain('`pr-reviewer`')
        ->toContain('`qa-tester`')
        ->toContain('gh pr checks <n> --watch')
        ->toContain('`## Self-check`')
        ->toContain('PR **description**')
        ->toContain('`jiannius-dev`')
        ->toContain('task agent');
});

it('agrees with step 8 of the jiannius-dev skill', function () {
    $skill = (string) file_get_contents(dirname(__DIR__, 2).'/resources/boost/skills/jiannius-dev/SKILL.md');

    expect($skill)
        ->toContain('`## Self-check`')
        ->toContain('gh pr checks <n> --watch')
        ->toContain('Don\'t write the `Self-check` record while any check is pending')
        ->toContain('the release PR')
        ->toContain('`self-check.md`');
});

it('falls back to a local run when the repo is out of Actions credit', function () {
    $root = dirname(__DIR__, 2);
    $rule = (string) file_get_contents(selfCheckRulePath());
    $skill = (string) file_get_contents($root.'/resources/boost/skills/jiannius-dev/SKILL.md');
    $reviewer = (string) file_get_contents($root.'/resources/claude/agents/pr-reviewer.md');

    foreach ([$rule, $skill] as $text) {
        expect($text)
            ->toContain('out of GitHub Actions credit')
            ->toContain('clean checkout of the PR head')
            ->toContain('`migrate:fresh --seed`')
            ->toContain('`php artisan playbook:check`')
            ->toContain('about two seconds with no steps run')
            ->toContain('`gh run view <run-id>` shows both')
            ->toContain('`vendor/bin/pint --test`')
            ->toContain('`composer audit --locked`')
            ->toContain('`npm run build` if the repo builds assets')
            ->toContain('wait for the monthly credit')
            ->toContain('running it again on the new head')
            ->toContain('re-run CI on the current head')
            ->toContain('CI out of credit — full suite green locally at `<sha>`');
    }

    expect($skill)->toContain('re-run CI on the current head and wait for green before it merges');
    expect($reviewer)->toContain('no CI run (out of credit)');
});

it('writes the rule byte for byte, as a regular file', function () {
    $dir = $this->fakeProject(boostJson(), installAgents: false);

    $this->artisan('playbook:sync')->assertExitCode(0);

    $target = $dir.'/.claude/rules/playbook/self-check.md';

    expect(is_file($target))->toBeTrue();
    expect(is_link($target))->toBeFalse();
    expect(file_get_contents($target))->toBe(file_get_contents(selfCheckRulePath()));
});

it('removes the rule when the agents are disabled', function () {
    $dir = $this->fakeProject(boostJson(), installAgents: false);

    $this->artisan('playbook:sync')->assertExitCode(0);
    expect($dir.'/.claude/rules/playbook/self-check.md')->toBeFile();

    config(['playbook.agents.enabled' => false]);

    $this->artisan('playbook:sync')->assertExitCode(0);

    expect($dir.'/.claude/rules/playbook')->not->toBeDirectory();
});

it('reports STALE when the rule is missing', function () {
    $dir = $this->fakeProject(boostJson());
    agentsGuidelinesCurrent($dir, $this->renderedGuidelines());

    unlink($dir.'/.claude/rules/playbook/self-check.md');

    $this->artisan('playbook:check')
        ->assertExitCode(CheckCommand::STALE)
        ->expectsOutputToContain('is not installed');
});

it('reports STALE when the rule was edited', function () {
    $dir = $this->fakeProject(boostJson());
    agentsGuidelinesCurrent($dir, $this->renderedGuidelines());

    file_put_contents($dir.'/.claude/rules/playbook/self-check.md', "Someone edited the rule.\n");

    $this->artisan('playbook:check')
        ->assertExitCode(CheckCommand::STALE)
        ->expectsOutputToContain('differs from the packaged source');
});

it('has the reviewer check every place a copied sibling is handled', function () {
    $root = dirname(__DIR__, 2);
    $reviewer = (string) file_get_contents($root.'/resources/claude/agents/pr-reviewer.md');
    $skill = (string) file_get_contents($root.'/resources/boost/skills/jiannius-dev/SKILL.md');

    expect($reviewer)
        ->toContain('mirrors an existing sibling')
        ->toContain('casts, validation, audits, exports, filters, resources and tests');
    expect($skill)->toContain('copies an existing sibling is handled everywhere the sibling is');
});
