<?php

declare(strict_types=1);

/**
 * Demo data for QA, and the one narrow place a local copy of production data may be used.
 *
 * These files are read by a model, so the wording is the product: the exception sentence in core,
 * the three data agents that point at it, QA and UI review that refuse it, and the worktree
 * procedure that gives QA its own database and Herd site.
 */
function demoDataText(string $relative): string
{
    return (string) preg_replace('/\s+/', ' ', (string) file_get_contents(dirname(__DIR__, 2).'/'.$relative));
}

it('carries the real-data exception in core, narrow and local', function () {
    expect(demoDataText('resources/boost/guidelines/core.blade.php'))
        ->toContain('**One narrow exception: a local copy of production data.**')
        ->toContain("Use one only when the person's task says the issue needs real data")
        ->toContain('only as `data-investigator`, `data-backfill` (dry run) or `debugger`')
        ->toContain('Send mail to the log (`MAIL_MAILER=log`)')
        ->toContain('run no queue worker or scheduler')
        ->toContain('make no third-party calls')
        ->toContain('Put nothing from it in issues, PRs, commits or screenshots')
        ->toContain('Never in QA or UI review')
        // The connection check now stops on a server, not on a local copy.
        ->toContain('stop if it is a production server');
});

it('has the three data agents point at the exception, and report that they used it', function () {
    foreach (['data-investigator', 'data-backfill', 'debugger'] as $agent) {
        expect(demoDataText("resources/claude/agents/{$agent}.md"))
            ->toContain("A local copy of production data is allowed only under the exception in the guidelines' production rule")
            ->toContain('`MAIL_MAILER=log`')
            ->toContain('If you used one, say so in your report');
    }

    foreach (['data-investigator', 'data-backfill'] as $agent) {
        expect(demoDataText("resources/claude/agents/{$agent}.md"))->toContain('stop if the connection is a production server');
    }

    expect(demoDataText('resources/claude/agents/data-backfill.md'))->toContain('the dry run is the only run on it');
});

it('keeps QA and UI review on made-up data, even when the task asks for real data', function () {
    expect(demoDataText('resources/claude/agents/qa-tester.md'))
        ->toContain('made-up demo data only, never real customer data and never a local copy of a production database, even when the task says the issue needs real data');

    expect(demoDataText('resources/boost/skills/jiannius-qa-tester/SKILL.md'))
        ->toContain('**Demo data only** — never real customer data, and never a local copy of a production database')
        ->toContain("The guidelines' real-data exception does not cover QA or UI review");

    expect(demoDataText('resources/boost/skills/jiannius-ui-review/SKILL.md'))
        ->toContain('**Demo data only** on every screenshot you publish, never a local copy of a production database');
});

it('runs QA in its own worktree, on its own database and Herd site, and cleans up', function () {
    $skill = demoDataText('resources/boost/skills/jiannius-qa-tester/SKILL.md');

    expect($skill)
        ->toContain('**QA runs in its own git worktree, never in the main checkout.**')
        ->not->toContain('Test in the main checkout')
        ->toContain('`<app>_fake_<task>`')
        ->toContain('`herd link <app>-<task>`')
        ->toContain('php artisan migrate:fresh')
        ->toContain('php artisan db:seed --class=DemoSeeder')
        ->toContain('Neither needs `--force`')
        ->toContain('Before anything writes, check the connection')
        ->toContain('seed by hand with its factories')
        ->toContain('recommend the repo add a `DemoSeeder`')
        ->toContain('A local app the PR calls')
        ->toContain('## 6. Clean up what the run created')
        ->toContain('herd unlink <app>-<task>')
        ->toContain('drop the <app>_fake_<task> database')
        ->toContain('worktree remove')
        ->toContain('so a leftover from a crash is found by it')
        ->toContain('*Apps only.*');

    expect(demoDataText('resources/claude/agents/qa-tester.md'))
        ->toContain('in its own git worktree named after the task')
        ->toContain('Never test in the main checkout')
        ->toContain('remove what you created, also after a failure')
        ->toContain('This is for apps only');
});

it('checks Herd did not rewrite the agent files, and keeps the main checkout untouched', function () {
    foreach (['resources/claude/agents/qa-tester.md', 'resources/boost/skills/jiannius-qa-tester/SKILL.md'] as $file) {
        expect(demoDataText($file))
            ->toContain('`.claude/`, `AGENTS.md` or `boost.json`')
            ->toContain("the main checkout's site")
            ->toContain("never edit the main checkout's `.env`");
    }
});

it('takes UI review screenshots in the starting checkout, because the worktree is removed', function () {
    expect(demoDataText('resources/boost/skills/jiannius-qa-tester/SKILL.md'))
        ->toContain("in the checkout you were started in, not in the task's worktree");

    expect(demoDataText('resources/boost/skills/jiannius-ui-review/SKILL.md'))
        ->toContain('which it removes at the end, so it saves the screenshots in the checkout it was started in');
});

it('has every app keep a DemoSeeder, guarded, and has pr-reviewer check it', function () {
    expect(demoDataText('resources/boost/skills/jiannius-dev/SKILL.md'))
        ->toContain('## The DemoSeeder (apps)')
        ->toContain('database/seeders/DemoSeeder.php')
        ->toContain('Made-up data only')
        ->toContain('never copied from a real database')
        ->toContain('a user for each role')
        ->toContain("abort_unless(app()->environment(['local', 'testing'])")
        ->toContain('A package')
        ->toContain('this rule does not apply to it');

    expect(demoDataText('resources/claude/agents/pr-reviewer.md'))
        ->toContain('In an app (not a package)')
        ->toContain('`database/seeders/DemoSeeder.php` is not extended')
        ->toContain('lacks the guard refusing to run outside `local` and `testing`');
});

it('leaves the team rules stricter, since a repo without playbook has no such agents', function () {
    expect(demoDataText('resources/team-rules.md'))
        ->toContain('Never run against, modify or deploy to production.')
        ->not->toContain('local copy of production');
});
