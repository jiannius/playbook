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
        // The connection check is positive: this machine or the named staging, nothing else.
        ->toContain('stop unless the database host is this machine or the staging the person named')
        ->toContain('Use only a copy the person already put on this machine')
        ->toContain('never fetch, dump or restore one from a production server')
        ->toContain('never print or use the credentials, tokens or integration settings stored in it')
        ->toContain('set `QUEUE_CONNECTION=null` so no job runs inline under `sync` either')
        ->toContain('or as a session doing that work itself because the agent is opted out')
        ->toContain('A dry run writes nothing permanent')
        ->toContain('A SQLite file on this machine counts as this machine; a tunnel or proxy to a remote database does not.');
});

it('has the three data agents point at the exception, and report that they used it', function () {
    foreach (['data-investigator', 'data-backfill', 'debugger'] as $agent) {
        expect(demoDataText("resources/claude/agents/{$agent}.md"))
            ->toContain("A local copy of production data is allowed only under the exception in the guidelines' production rule")
            ->toContain('`MAIL_MAILER=log`')
            ->toContain('If you used one, say so in your report');
    }

    foreach (['data-investigator', 'data-backfill', 'debugger'] as $agent) {
        expect(demoDataText("resources/claude/agents/{$agent}.md"))
            ->toContain('stop unless the database host is this machine, or the staging the person named')
            ->toContain('the person already put the copy on this machine (never fetch, dump or restore one from a production server)')
            ->toContain('A SQLite file on this machine counts as this machine; a tunnel or proxy to a remote database does not.')
            ->toContain('`QUEUE_CONNECTION=null` so no job runs inline')
            ->not->toContain('looks like production')
            ->not->toContain('if the connection is a production server');
    }

    expect(demoDataText('resources/claude/agents/data-backfill.md'))
        ->toContain('the dry run is the only run on it and writes nothing permanent')
        ->not->toContain('write only what the task needs');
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
        ->toContain('that branch is trusted, as it is not a PR')
        ->toContain('Any token or URL the app under test needs comes from the other app\'s demo data')
        ->toContain('`composer install`, `npm ci`, `npm run build`')
        ->not->toContain('`npm install`, `npm run build`')
        ->toContain('`MAIL_MAILER=log`, `QUEUE_CONNECTION=sync`, `FILESYSTEM_DISK=local`')
        ->toContain('unique `CACHE_PREFIX` and `REDIS_PREFIX`')
        ->toContain('Blank every third-party key and token')
        ->toContain('run `herd isolate <version>` right after step 5 and then `composer install` again')
        ->toContain('A tunnel or proxy to a remote database is not a local host')
        ->toContain('`<wt>` is the worktree\'s path: a directory named after `<task>`, outside the main checkout\'s tracked tree')
        ->toContain('A session\'s worktree guard may refuse `git worktree add` under `<main>/.claude/worktrees/`')
        ->not->toContain('<main>/.claude/worktrees/<task>')
        ->toContain('Drop a multi-line value (a private key or certificate) whole')
        ->toContain('`php artisan config:show app.name` runs')
        ->toContain('Read `DB_CONNECTION` from this copy: never assume the engine')
        ->toContain('seed an API user with whatever role or tier its API requires')
        ->toContain('Check the HTTP status code before you read a response body')
        ->toContain("mint a new API token in that app's fake database and write it into the app-under-test's worktree `.env`")
        ->toContain('Check whether the app redirects to https')
        ->toContain('run `herd unsecure <app>-<task>` before `herd unlink`')
        ->not->toContain('unless the app needs https')
        ->toContain('`db:show` Tables and Size are server-wide on MySQL 8.x')
        ->toContain('count the tables where `table_schema` is `<app>_fake_<task>`')
        ->toContain('Clean up only after that: Vite can write a `.vite` cache')
        ->toContain('fail with "Directory not empty"')
        ->toContain('delete that exact directory by hand, and only after confirming it is the task\'s `<wt>` path')
        ->toContain('Everything below holds whether this skill runs in the `qa-tester` agent (hidden browser) or in the main session (a visible browser)')
        ->toContain('For SQLite, check the file is under the worktree instead')
        ->toContain('confirm `<task>` is not empty')
        ->toContain('`git -C <wt> rev-parse --show-toplevel` prints exactly that worktree path')
        ->toContain('what `status --porcelain` showed before you cleared it')
        ->toContain('A feature that needs a sandbox key is the tester\'s decision')
        ->toContain('an environment gap, not a PR bug')
        ->toContain("QA's throwaway app uses `QUEUE_CONNECTION=sync` on demo data; a real-data run (never QA) uses `null`")
        ->not->toContain('state in your report that no third-party call')
        ->toContain('MySQL or MariaDB')
        ->toContain('PostgreSQL')
        ->toContain('SQLite')
        ->toContain('drop only a database named exactly `<app>_fake_<task>`')
        ->toContain('`git clean -fd -- .claude AGENTS.md boost.json`')
        ->toContain('`git worktree remove` refuses when tracked files are modified or untracked files exist, and `--force` is banned')
        ->toContain('checkout -- .')
        ->toContain('never the main checkout')
        ->toContain('`before_note` records any difference in the data')
        ->toContain('## 6. Close the browser, then clean up what the run created')
        ->toContain('herd unlink <app>-<task>')
        ->toContain('worktree remove')
        ->toContain('so a leftover from a crash is found by it')
        ->toContain('*Apps only.*');

    expect(demoDataText('resources/claude/agents/qa-tester.md'))
        ->toContain('in its own git worktree named after the task')
        ->toContain('Never test in the main checkout')
        ->toContain('remove what you created, also after a failure')
        ->toContain("in a directory outside the main checkout's tracked tree")
        ->toContain('after the browser is closed, step out of the worktree')
        ->toContain('`git clean -fd -- .claude AGENTS.md boost.json`')
        ->toContain('force `MAIL_MAILER=log`, `QUEUE_CONNECTION=sync`, `FILESYSTEM_DISK=local` and unique cache and Redis prefixes')
        ->toContain('clear that throwaway worktree with `git checkout -- .` and `git clean -fd`')
        ->toContain('confirm `<task>` is not empty and that `git -C <path> rev-parse --show-toplevel` prints exactly that worktree\'s path')
        ->toContain('report what `git status --porcelain` showed')
        ->toContain('a feature that needs a sandbox key is the tester\'s decision')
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
        ->toContain("throw_unless(app()->environment(['local', 'testing']), RuntimeException::class")
        ->not->toContain('abort_unless')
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

it('offers the org-level sentence as optional, and keeps the exception in core', function () {
    expect(demoDataText('CHANGELOG.md'))
        ->toContain('Optional, for the person (that file is outside this repo)')
        ->toContain("A repo's own rules may allow a local copy of production data for investigation; follow them, and never use one anywhere else.");
});
