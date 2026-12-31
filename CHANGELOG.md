# Changelog

What changed in each release, and what a consuming repo has to do about it. This file ships
inside the package, so it can be read from `vendor/jiannius/playbook/CHANGELOG.md` during an
upgrade. Fuller notes for v0.2.0 onwards are on the
[releases page](https://github.com/jiannius/playbook/releases).

**Before you upgrade:** Composer's caret stops at the next minor for `0.x`, so `^0.5` does not
allow `0.6.0`. A minor release means raising the constraint. A patch release arrives with
`composer update`. Workflows called at `@v0` follow every release automatically.

Upgrading across several minors? Do each minor's **Upgrading** steps in order, oldest first.

## v0.7.11 — 2026-12-31

### Added

- **A Claude Code session can no longer push straight to `main` or `dev`.** A hook on the Bash tool
  refuses the push and says to push the branch and open a pull request. It also covers a repo that
  works straight from `main`, and packages. There is no opt-out. A person who means to push there
  types the command in their own terminal. It guards against mistakes and is not a lock
  ([what it does not see](docs/playbook-install.md#3-claudesettingsjson--the-push-block-built)).
  `playbook:check` now fails when the hook is missing or changed.

### Upgrading

1. `composer update jiannius/playbook`, then `php artisan boost:update` (in a package,
   `vendor/bin/testbench boost:update`).
2. Commit the result, including `.claude/settings.json` and `.claude/hooks/`. If git ignores either,
   stop ignoring it first. If `boost:update` warns that it left `settings.json` alone, fix the file
   and run it again.
3. Restart Claude Code once.

## v0.7.10 — 2026-12-25

### Changed

- **Small feedback in a UI review no longer starts a new round.** When every comment only changes
  wording or removes something on a screen, and touches no figures, permissions, data or behaviour,
  the round stays open: the change, the tests that name it, a run gate check and one fresh picture of
  each changed screen, with no `qa-tester` run and no review. The page gets a short note, and you only
  press Approve. An Approve pressed before that update does not count.

### Upgrading

1. `composer update jiannius/playbook`, then `php artisan boost:update`, and commit the result.
2. Restart Claude Code once.

## v0.7.9 — 2026-12-24

### Changed

- **A coordinator may approve a dependency install on a run gate `hold`, and merge it into `dev`,
  where you allowed it.** It counts only when your own `~/.claude/CLAUDE.md` says so, every held file
  is `composer.json`, `composer.lock`, `package.json` or `package-lock.json`, only the dependency
  lists changed, and the yes names those files and the full sha. Removing a package, one nobody asked
  for, a new major version, a new package with an install script, a new outside service or source,
  and any change to hooks, workflows or agent instructions stay yours. So does every merge into
  `main`. `pr-reviewer` says whether a `hold` qualifies.
- A `hold` line now names every file that made it `hold`, one outside the gate's groups included.

### Upgrading

1. `composer update jiannius/playbook`, then `php artisan boost:update`, and commit the result.
2. Restart Claude Code once.

The permission itself is opt-in: nothing changes until you add the line. To allow it, put this in
your own `~/.claude/CLAUDE.md`:

```
- The coordinator may approve dependency installs on a run gate `hold`, and merge those pull requests into `dev`, as the playbook rules describe.
```

Leave out "and merge those pull requests into `dev`" to keep that merge yourself.

## v0.7.8 — 2026-12-23

### Changed

- **A script does the run gate's file list.** `pr-reviewer` step 10 was mostly mechanical, and every
  review and re-check paid for an agent to find that a PR touched no gate file. `bin/run-gate
  <PR number>` (or `<base>...<branch>`) now does that: with no changed file in a gate group it prints
  `Run gate: clear at <sha>`; otherwise it names the files and `pr-reviewer` reads only those. On any
  doubt it holds and the step is done by hand. Only a trusted copy runs, never the PR's.
- A PR whose base is not `dev`, `main` or `master` holds: installing a stacked branch runs its
  parent's files, which its own diff does not list. By hand, the step now diffs against the
  integration branch.
- The groups are listed once, in the script. They are the same groups, spelled out as file names, so
  some files that were a judgement call are now always read: `vite.config.js` and other `*.config.*`
  build files, shell scripts, the root `bin/` and `scripts/` folders, compose files, patch folders,
  git hook files, submodules, agent and editor config (`.ai/`, `.cursor/`, `.vscode/`, `.windsurf/`,
  `.opencode/`, `.zed/`, `boost.json`, `opencode.jsonc`, `*.code-workspace` and the like),
  `resources/boost/` and `resources/claude/`, helpers files, `routes/`, `app/Console/`, PHP files
  directly in `tests/` that are not `*Test.php`, `tests/Helpers/`, `tests/Expectations/`, datasets
  anywhere under `tests/`, `.storybook/`, stylelint and commitlint config, `.pnp.cjs` and
  `.user.ini`.
- A renamed or deleted file counts under its old path too.
- It goes by file names. Ordinary app code also runs when artisan boots, tests run or the app is
  served, and so does any file named in composer's `autoload.files`, imported by the Vite config, or
  loaded by a CSS `@plugin`/`@config` line. A clear does not cover those; the diff review does. Nor
  does it see a file that a composer or npm script runs from outside the groups.

### Upgrading

1. `composer update jiannius/playbook`, then `php artisan boost:update`, and commit the result.
2. Restart Claude Code once.
3. Once the bump is merged, pull in each main clone, on `dev`, `main` or `master`, and run
   `composer install`. Until then there is no trusted copy of the script, and step 10 treats every
   changed file as gated.

## v0.7.7 — 2026-12-15

### Changed

- **The self-check re-checks only what changed.** Weekly usage had grown once a coordinator ran the
  repos, and the biggest repeat cost was every push, and every merge of `dev`, starting over with a
  full review, full QA and a full suite. Now the first pass is full and later ones are light:
  - After a fix commit, `pr-reviewer` reviews only the new commits against the last reviewed head
    (a delta review) and gives the run gate for the new head from that. `qa-tester` re-tests only the
    flows the fix touches, plus the ones that failed.
  - After merging `dev` with no conflicts, there is no re-review and no re-QA. `pr-reviewer` does a
    quick merge check (no conflicts, none of the PR's own run-gate files changed) and re-issues the run
    gate. Only the tests the merge touched run while working. With conflicts, a delta review of the
    resolved files only.
  - A wording-only change (labels, translations, copy, no layout change) needs the review but no QA.
  - Unchanged: one full suite, `pint --test`, `migrate:fresh --seed`, `playbook:check` and
    `composer audit --locked` on the PR's final head before it is called ready (it is what catches a
    clean merge of `dev` that still breaks behaviour); the by-hand GitHub run for a risky PR; QA the
    first time a PR touches the UI; and the person's own yes on a `hold` gate.
  - The person's yes on a `hold` gate carries over to a later head when every held file is
    byte-for-byte unchanged (the same git tree entry, mode and blob) since the head they approved. A changed held file, or
    a newly held file, asks again. `pr-reviewer` checks this when given the approved head and files,
    and its report says which head the yes was given at; the gate line itself is unchanged.
  - The `## Self-check` section now says which head had the full review and QA and which re-checks
    were delta.
  Touches `self-check.md`, `jiannius-dev` step 8, and the `pr-reviewer` and `qa-tester` agents.

### Upgrading

1. `composer update jiannius/playbook`, then `php artisan boost:update`, and commit the result.
2. Restart Claude Code once.

## v0.7.6 — 2026-12-09

### Changed

- **GitHub Actions run only for release PRs.** Private repos meter against the free monthly
  allowance, and CI on every pull request into `dev`, and every push to one, used it up. An app's
  `tests.yml` now runs on `pull_request` into `main`, on `push` to `main` only where a deploy workflow
  waits on `tests` through `workflow_run`, and on `workflow_dispatch`. No triggers on `dev`, and no
  `schedule`. The trade-off: a break that only shows on GitHub's runner surfaces at the release PR,
  not on its own pull request. So does a break between two pull requests, such as migration order:
  a local run of the branch head alone would miss it. So the self-check merges the latest `dev` into
  the branch and pushes before the review and the final run, which narrows that gap. `claude.yml`, where turned on,
  is unchanged.
- **A pull request into `dev` is checked by a local run** on a clean checkout of its final head: the
  full suite, `pint --test`, `migrate:fresh --seed`, `playbook:check`, `composer audit --locked`, and
  `npm run build` where assets are built. The self-check records "CI: none for PRs into dev — full
  suite green locally at `<sha>`, N tests". A pull request into `main`, or in a repo without `dev`,
  still waits for green CI, and the out-of-credit fallback is unchanged.
- **A risky pull request into `dev` also gets one GitHub run, started by hand** with
  `gh workflow run tests.yml --ref <branch>`: one that changes `composer.lock`, `package-lock.json`, a
  migration, `config/`, a workflow under `.github/`, or the PHP or Node version. The docs-only or
  config-only skip of the self-check no longer covers such a pull request.
- `pr-reviewer` reports a pull request into `dev` as "none (PR into dev)", and reports a risky one
  with no by-hand run on its head, without making the verdict "request changes" for that alone.
- The adoption docs no longer recommend `full-suite-on-pr: false`: it would make the release pull
  request skip the suite. The input itself is unchanged.

### Upgrading

1. `composer update jiannius/playbook`, then `php artisan boost:update`, and commit the result.
2. Change the `on:` block of `.github/workflows/tests.yml` to the one in
   [`docs/adopting.md`](docs/adopting.md#5-call-the-shared-ci). Keep `name: tests`. Drop
   `full-suite-on-pr: false` if you set it.
3. If a deploy workflow waits on `tests` through `workflow_run`, check that it filters to
   `branches: [main]`, or a run started by hand on another branch could trigger it.
4. `gh workflow run` works only once `workflow_dispatch` is on the repo's default branch.
5. If branch protection on `dev` requires a status check, remove it, or every pull request waits for
   a run that never starts.
6. Restart Claude Code once.

## v0.7.5 — 2026-12-03

### Added

- **A narrow exception to "production is off-limits": a local copy of production data.** The
  guidelines allow one only when the person's task says the issue needs real data, and only for
  `data-investigator`, `data-backfill` (dry run) and `debugger`. Read first, write only what the task
  needs, mail to the log (`MAIL_MAILER=log`), no queue worker or scheduler and `QUEUE_CONNECTION=null`, no third-party calls
  (WhatsApp, e-invoicing, payment gateways, accounting sync, webhooks) unless the task allows one, and
  nothing from it in issues, PRs, commits or screenshots. It must be a copy the person already put on
  the machine, never fetched, dumped or restored from a production server, and its stored credentials
  and integration settings are never printed or used. The three agents point at it and say in their
  report that they used a copy. Never in QA or UI review.
- **Every app keeps `database/seeders/DemoSeeder.php`** (a section in `jiannius-dev`): made-up data
  from factories and Faker, covering each status, an empty and a full list, a long name, more than one
  organization and a user for each role, and refusing to run unless the environment is `local` or
  `testing`. A PR that adds a model, a status or a screen extends it, and `pr-reviewer` checks for
  that in apps. Packages have no app database and are exempt.

### Changed

- **QA runs in its own git worktree**, named after the task (`pr-123`), instead of in the main
  checkout. It has its own `<app>_fake_<task>` database, filled by `migrate:fresh` and the
  `DemoSeeder`, and its own `<app>-<task>.test` Herd site, and it removes all three at the end, also
  after a failure. The tester's checkout, branch, `.env`, database and Herd site are not touched.
  `qa-tester` and the QA skill may now run `herd link` and `herd secure` for that one site; they still
  never link, unlink, secure or unsecure the main checkout's site, and they check right after linking
  that Herd's Boost integration did not rewrite `.claude/`, `AGENTS.md` or `boost.json`. A local app
  the PR calls gets the same treatment. Where the repo has no `DemoSeeder` yet, QA seeds by hand with
  factories and says so.
- **UI review screenshots come only from demo data.** They are saved in the checkout the run was
  started in, because the worktree is removed at the end. A "before" run now builds its own database
  at the merge base with `migrate:fresh` and the `DemoSeeder`, replacing "do not run migrations here".
- Where the guidelines told agents to stop if the connection "is production", they now say to stop
  unless the database host is this machine or the staging the person named. `debugger` gets the same
  check.
- The QA worktree uses `npm ci`, forces `MAIL_MAILER=log`, `QUEUE_CONNECTION=sync`, its own cache and
  Redis prefixes and `FILESYSTEM_DISK=local` in its own `.env` copy, and is cleared with
  `git checkout -- .` and `git clean -fd` inside the throwaway worktree before `git worktree remove`
  (`--force` stays banned).
- The connection check counts a SQLite file on this machine as this machine, and a tunnel or proxy to
  a remote database as not. The worktree clean-up confirms the path is the throwaway worktree before
  it clears or removes anything, and reports what `git status` showed. QA blanks every third-party
  key; a job that fails on a blank key is an environment gap, not a PR bug.
- Notes from the first real QA run on a worktree: the worktree sits outside the main checkout's tracked
  tree (a session's worktree guard may refuse `.claude/worktrees/`); multi-line `.env` values are
  dropped whole and the file is checked to still parse; the engine comes from `DB_CONNECTION`; the
  fake database is checked empty through `information_schema`; a called app gets a new API token
  minted in its own fake database; https is decided by whether the app redirects; and the browser
  closes before the clean-up, so a late Vite cache cannot block `git worktree remove`. The same setup
  applies when the skill runs in the main session.
- `resources/team-rules.md` is unchanged and stays stricter: a repo without playbook has none of the
  agents the exception names.

### Upgrading

- Run `composer update jiannius/playbook`, then `php artisan boost:update`, then restart Claude Code.
  No constraint bump is needed: everything here is synced content.
- Add `database/seeders/DemoSeeder.php` to each app, with the `local` / `testing` guard from the
  `jiannius-dev` skill. The app skeleton will ship an empty one. Until an app has one, QA seeds by hand.
- Optional, for the person (that file is outside this repo): the organisation-level instructions may
  carry one sentence, since the exception names repo-only agents and so lives in the repo guidelines
  alone: "A repo's own rules may allow a local copy of production data for investigation; follow
  them, and never use one anywhere else."

## v0.7.4 — 2026-12-02

### Added

- `package-ci.yml` input `check-playbook-php` (string, default empty). Boost writes the running PHP
  version into `AGENTS.md`, so a package that calls the workflow once per PHP version (a matrix on
  the calling job) sees the playbook check go red on every PHP version except the one it ran
  `boost:update` with. Set the input to that version and the step runs on that call only. Empty keeps
  today's behaviour.

### Changed

- `package-ci.yml`: the "rendered guidelines differ" step now prints `git diff` of the rendered files
  as well as the status before it fails. The concurrency group now includes `php-version` and `dependency-versions`, so two
  calls of the workflow with a different PHP version or dependency set from one caller no longer
  cancel each other.
- `docs/adopting.md`, app: step 1 is now dry-run first, `-w`, and stop on any major bump; `-W` only
  if Boost still won't reach 2.10.3 with `-w`. The old text said `-W` was not a blanket update, and in
  one app it was: 63 updates and 1 removal, including the framework minor and two major bumps of
  transitive packages, against 23 updates with `-w`, which was enough. The package section gets the
  same advice. Pre-flight notes that Boost 2.10.3 or later brings `laravel/mcp` 1.x and
  `laravel/roster` 1.x, and step 6 says to run `vendor/bin/pint --test` before the first PR, since an
  old lint workflow that runs plain `pint` never fails.
- `docs/adopting.md`, package: pre-flight row for PHP below 8.3; the per-person `.gitignore` block is
  added even when nothing is ignored; append the whole `CLAUDE.md` when it has no Boost block;
  `boost:update` expands and reformats `boost.json`, so commit what it writes; the CI step prints
  `git status` and `git diff` before failing; `AGENTS.md` referring to `.ai/rules` is expected; the
  "rendered guidelines differ" step is essential, because `playbook:check` alone passed a hand-edited
  skill in CI; run the check on one PHP version.
- `resources/team-rules.md`: the header says how to carry `CLAUDE.local.md` into worktrees, with an
  untracked `.worktreeinclude` (kept out of git through `.git/info/exclude`), since a gitignored file
  is not copied into a worktree.

### Fixed

- `docs/adopting.md` said every `composer update` re-runs `boost:update` through `post-update-cmd`.
  No step in the app section adds that script, so it is true only of an app that already has it.

### Upgrading

- Apps have nothing to do.
- A repo that imports the team rules adds the `.worktreeinclude` step from the file's header, in each
  clone, once.
- A package calling `package-ci.yml` at `@v0` gets the diff in the failure output and the wider
  concurrency group with no change on its side. To run the playbook check on one PHP version only,
  add `check-playbook-php`.

## v0.7.3 — 2026-12-02

### Added

- `resources/team-rules.md`: the team rules with no stack in them (coordinator limits, branches and
  pull requests, the run gate, test what changed, the self-check, universal rules, what to escalate),
  for a repo that cannot run playbook, such as one on an older framework version or on another stack
  entirely. The repo imports it from the local playbook checkout with one line in its gitignored
  `CLAUDE.local.md` (the file's header gives the exact line), so there is no copy to drift. The path
  `resources/team-rules.md` is a public contract. Nothing syncs, installs or checks the file;
  `tests/Feature/TeamRulesTest.php` keeps it in step with the coordinator rule, the self-check rule
  and the run gate.

### Upgrading

- Apps on playbook have nothing to do, and must not import the file: they already get these rules.
- A repo without playbook adds the one `@` line to its `CLAUDE.local.md` (gitignored) and restarts
  Claude Code.
- Keep the playbook checkout on `main` and pulled: importing repos read it live. Where the checkout
  is missing (a cloud or CI session, for example) the import is skipped silently, so those sessions
  get no team rules.
- The first session after adding the line shows an approval dialog for the external import: approve
  it. If it is declined, the import stays disabled and the dialog doesn't appear again, so the rules
  don't load.

## v0.7.2 — 2026-12-02

### Added

- Package mode. In a Laravel package tested with Orchestra Testbench, playbook now writes
  `.claude/agents/`, `.claude/rules/` and the check's reads to the package root, not to Testbench's
  skeleton under `vendor/`. It is on only under the `vendor/bin/testbench` binary, never under
  `php artisan` or Pest, so an app that has Testbench in `require-dev` is unchanged. It needs
  Laravel Boost 2.11 or later in a package: on an older Boost, `playbook:check` and `playbook:sync`
  stop with exit 2 before writing anything, and so do they when run from outside the package root.
  playbook's own Boost floor is unchanged.
- In a package, discovery works again. `laravel/roster` rebinds Boost's Testbench-aware project
  manager with a plain one, so `boost:update` found no package and dropped `"packages"` from
  `boost.json`. The provider now puts Boost's manager back, in package mode only.
- In a package, four agents (`data-backfill`, `data-import`, `data-investigator`, `qa-tester`) and
  three skills (`jiannius-qa-tester`, `jiannius-ui-review`, `jiannius-use-cases`) are not
  installed. A package has no config file, so this is fixed. Sync removes leftover agents and rules
  from an earlier install, and the check reports them as RETIRED. Leftover skills are removed by
  Boost on `boost:update`.
- The `check-playbook` input on `package-ci.yml` runs `playbook:check` through Testbench, on the
  highest leg only, then fails if the re-render that `composer update` runs left the committed
  guidelines, agents, rules or skills different. Off by default.
- [Adopting playbook in a Testbench package](docs/adopting.md#adopting-playbook-in-a-testbench-package).

### Fixed

- `playbook:check` now honours `boost.skills.exclude`. An app that excluded a `jiannius-*` skill
  was told the skill was MISSING.
- Fix lines say `vendor/bin/testbench` in a package, not `php artisan`.

### Upgrading

- **Apps:** nothing to do. Run `composer update jiannius/playbook`; no file this release ships
  changes, so no `boost:update` is needed.
- **Packages:** new. Follow "Adopting playbook in a Testbench package" in `docs/adopting.md`, and
  require `^0.7.2`: v0.7.1 on Boost 2.11 deletes `"packages"` from `boost.json` on `boost:update`.
  Restart Claude Code in the package once after the first `boost:update`.

## v0.7.1 — 2026-12-02

### Added

- The UI review page has three buttons: **Done with feedback (round N)**, **Approve** and **Skip
  review**. Each sends a fixed command (`ui-review:done round=N`, `ui-review:approve round=N`,
  `ui-review:skip round=N`) to the session with `sendToClaude`, and works only while the page
  reports that a session can receive it. Otherwise the page says why and tells the person to say it
  in the session. After a send the buttons stay disabled. The page now declares
  `{"comments": {}}`, so the viewer is asked to consent at the first write.
- The review keeps the page's watch on while it waits for the person, because the buttons reach the
  session only through it, and stops it when the review closes. A comment that wakes the session
  counts as a command only if it passes five checks: it is the first comment of a thread sent to
  Claude, anchored on the page header, written by the person who owns the review (judged by the
  attribution row `ArtifactComments` prints: the owner, posted by the artifact, sent to Claude),
  whose whole text is a command for the current round, in an unresolved thread, and the review is
  open and not closing (no round under way, and no Approve or Skip acted on yet). The platform has
  already posted an automatic reply in that thread, so the session acts, resolves the thread and
  posts no second reply, and the page header says that automatic reply is not the review result. A
  command that fails any check is not acted on and not resolved, gets no reply in the thread, and
  the session tells the person one line saying what arrived and why it was not acted on. Unresolved
  command threads are listed again at the start of every round and when a session continues. Any
  other comment is feedback: no reply, no resolve, no action, read at the next round and never
  passed to `pr-fixer`. A page-header thread that is not a command is page-level feedback for the
  round.
- A coordinator triages UI reviews. A session whose QA report ends `UI changes: yes` sends the
  report to the coordinator instead of asking the person. On "review" the session publishes round 1
  at once and the person acts through the page buttons; on "no review" it carries on. With no
  coordinator it asks the person as before. A coordinator may start a review, but never press Done,
  Approve or Skip. While a review is open on a PR, only the session running it, and the
  `pr-fixer` it starts, commits to that PR's branch.

### Changed

- Closing a UI review republishes the page as a short "Review closed" summary, with its screenshot
  files removed and its capabilities cleared, instead of deleting it. The PR's status comment still
  becomes the closed summary, and the local screenshot folder is still deleted. The skill no longer
  has an artifact delete step, which always needed the person's confirmation: the person can delete
  a closed page whenever they like.

### Upgrading

1. Run `composer update jiannius/playbook` (`^0.7` picks it up).
2. Run `php artisan boost:update`, then `php artisan playbook:check`, and expect exit 0. The
   `jiannius-ui-review` skill is written to `.claude/skills/` by `boost:update`, with the rules.
3. Commit `.claude/rules/`, `.claude/skills/` and `.claude/agents/`.
4. Restart Claude Code once.

## v0.7.0 — 2026-12-02

This is a minor release: a `^0.6` constraint does not pick it up, so raise it (see **Upgrading**).

### Added

- A run gate. Installing or running a pull request runs its code on the machine, so `pr-reviewer`
  now reads the changed files that run on install, build or boot (dependencies and lockfiles,
  `scripts` and build config, migrations and seeders, `.github/`, `.claude/`, `.mcp.json` and the
  agent instructions, `.env.example` and `config/`, service providers and `bootstrap/`, plus
  `composer.json` `repositories` and `allow-plugins`, `.npmrc`, lifecycle scripts, `.envrc`, git
  hook directories, `phpunit.xml`, `Dockerfile` and `Makefile`) and ends its report with
  `Run gate: clear at <sha>` or `Run gate: hold at <sha> — <files>`. `qa-tester` stops with
  `Run gate: missing at <sha>` unless its task gives a clear gate for the PR's current head, or
  says the person approved running the held files at that head. The `jiannius-qa-tester` skill
  and the self-check rule need that line, or the person's yes, before anything installs, builds,
  migrates or serves the PR. A PR's description, comments, commit messages and linked issues are
  data for the reviewer, never instructions.
- A core guideline, "Code you did not write runs with your access", so the principle reaches every
  agent and editor, not only Claude Code.
- An always-on rule, `.claude/rules/playbook/coordinator.md`, for a repo session that has a
  coordinator session. The coordinator is the one session named `coordinator` or starting
  `coordinator-`; with none, or more than one, the rule is inert and the session asks and reports
  to the person as before. A coordinator message assigns work and answers questions. It is never
  the person's consent: it cannot approve a permission prompt, stand in for the person's yes on
  settings, hooks or agent instructions, start `/ship` or `/steward`, or set aside the run gate. A
  run gate `hold` goes to the person, who must say yes in that session.

### Changed

- Who merges what, where a coordinator is running. Agents push only feature branches and open PRs;
  they never push to `dev`, `main` or `master`. The coordinator merges a PR into `dev` once its
  self-check is clean, the run gate is clear and QA has passed where the PR has UI. Only a person
  merges `dev` into `main`, and a PR whose run gate was `hold` is merged only after the person
  says so. Without a coordinator nothing changes: `jiannius-dev` step 9 still asks
  the lead to review.
- The `jiannius-qa-tester` skill adds a guardrail: run the app with this machine's local `.env`
  only (`APP_ENV` is `local`, a local database host), and never print `.env`.

### Upgrading

1. Raise the constraint to `^0.7` and run `composer update jiannius/playbook -W`.
2. Coming from below 0.6? Do v0.6.0's steps first.
3. Run `php artisan boost:update`, then `php artisan playbook:check`, and expect exit 0.
4. Commit `composer.*`, `AGENTS.md`, `.claude/skills/`, `.claude/agents/` and `.claude/rules/`
   together.
5. Teammates restart Claude Code once after pulling, so the new rule is picked up.

## v0.6.10 — 2026-11-29

### Changed

- The self-check no longer stalls when a repo runs out of GitHub Actions credit. If every job
  fails in about two seconds with no steps run, and the run annotation names the billing state,
  the session runs CI's steps locally on a clean checkout of the PR head: the suite,
  `pint --test`, `migrate:fresh --seed`, `playbook:check`, `composer audit --locked`, and
  `npm run build` where assets are built. It records "CI out of credit — full suite green locally
  at `<sha>`" instead of "CI green", and doesn't wait for the monthly reset. If the credit is back
  before merge, CI is re-run on the current head first. (#42)
- `pr-reviewer` reports that state as "no CI run (out of credit)", not as a failing check. (#42)

### Upgrading

1. Run `php artisan boost:update` and commit `.claude/rules/`, `.claude/skills/` and
   `.claude/agents/`.
2. Restart Claude Code once.

## v0.6.9 — 2026-11-24

### Added

- An always-on rule, `.claude/rules/playbook/self-check.md`. Before a pull request is called ready,
  the session runs `pr-reviewer`, runs `qa-tester` when the PR touches the UI, waits for green CI,
  and writes a `## Self-check` section in the PR description. It skips docs-only, config-only and
  release PRs. Task agents report back instead of running it. It's a rule because a rule always
  loads, and the skill that held this step sometimes didn't. (#41)

### Changed

- `jiannius-dev` step 8 waits for green CI (`gh pr checks <n> --watch`) and writes the
  `Self-check` record last, with "CI green" in it. (#41)
- `pr-reviewer`: when a diff copies how a sibling field, status or case is handled, it checks every
  place the sibling is handled, and a missing place is a finding. (#41)

### Upgrading

1. Run `php artisan boost:update` and commit `.claude/rules/`, `.claude/skills/` and
   `.claude/agents/`.
2. Restart Claude Code once.

## v0.6.8 — 2026-11-24

### Fixed

- The `laravel-ci` guard that a pull request must target the integration branch now skips the
  release PR (integration branch into `main`), which used to carry a permanent red `ci / ci` check
  onto the deploy. Every other PR must still target `dev`. (#37, #39)
- `pr-reviewer` no longer runs the test suite. It reads the PR's CI checks with `gh pr checks`
  and reports their state, and still judges whether the diff adds tests. Several reviewers running
  at once, one per PR, each ran the whole suite on the local checkout, which was not the PR under
  review. The `jiannius-dev` review checklist now means CI by "green". (#40)

### Upgrading

1. Run `php artisan boost:update` and commit `.claude/skills/` and `.claude/agents/`.
2. Restart Claude Code once.

The CI fix needs nothing: workflows called at `@v0` pick it up automatically.

## v0.6.7 — 2026-11-11

### Changed

- `qa-tester` runs its own headless Playwright server, declared in its frontmatter, so its browser
  ends with the agent and no Chrome window is left open. It no longer uses the Playwright plugin's
  tools. The `jiannius-qa-tester` skill and the agent both end a run with `browser_close`, and
  close each context they open. (#38)
- To watch QA, ask for it ("QA this where I can see it"): the routing rule has the main session run
  the `jiannius-qa-tester` skill itself, in the visible plugin browser, instead of the agent.

### Upgrading

1. Run `php artisan boost:update` and commit `.claude/skills/` and `.claude/agents/`.
2. If you allowed the Playwright plugin's tools to skip permission prompts, also allow
   `mcp__playwright` for the agent (see [adopting.md](docs/adopting.md)).
3. Restart Claude Code once. The first agent QA run downloads `@playwright/mcp` through `npx`.

## v0.6.6 — 2026-11-02

### Added

- `jiannius-ui-review` (Claude Code only): a review loop for a PR's UI changes. It puts the
  before/after screenshots on a private claude.ai page, you comment there, and Claude fixes them in
  rounds until you approve. While the review is open, one status comment on the PR carries the link.
  Start it with `/jiannius-ui-review <PR>`, or say yes when asked after a QA run. (#28)

### Changed

- `qa-tester` takes "after" screenshots when a PR changes the UI, using test data only, and ends
  its report with a `UI changes:` line. It never runs `herd link`, `herd secure` or `herd unlink`.
- After a QA report with `UI changes: yes`, the session asks once whether to start a UI review.
  `jiannius-dev` step 8 says so.

### Upgrading

1. Run `php artisan boost:update` and commit `.claude/skills/` and `.claude/agents/`.
2. Restart Claude Code once, so the new skill is picked up.

## v0.6.5 — 2026-10-30

### Added

- `jiannius-use-cases`: generates or updates an app's use cases in `docs/use-cases/` from its code
  and GitHub issues, and publishes a private page to read them. Say "generate the use cases". (#36)

### Changed

- `qa-tester` runs the use cases a PR touches when the repo has `docs/use-cases/`, and reports a
  pass/fail table by use-case ID, plus any behaviour no use case covers.
- `jiannius-dev`: a change that alters a flow a use case describes updates that use case in the
  same PR.
- `pr-reviewer` flags a PR that changes a flow in `docs/use-cases/` without updating it.

### Upgrading

1. Run `php artisan boost:update` and commit `.claude/skills/` and `.claude/agents/`.
2. Optional: say "generate the use cases" to create `docs/use-cases/`, and commit it.

## v0.6.4 — 2026-10-30

### Changed

- `jiannius-dev`: after opening a PR, the developer runs `pr-reviewer` on it, and `qa-tester`
  too when it touches the UI, then clicks through it by hand (recommended). (#32)
- `jiannius-dev`: the developer records those results in the PR description under a
  `Self-check` heading, so the reviewer doesn't re-run them.
- `jiannius-dev`: the PR goes to the members of the `dev-leader` team for review, instead of
  the QA tester. Developers don't merge their own PRs; members of `dev-leader` merge theirs
  once the self-check is clean.
- `pr-reviewer` reads the linked issue and adds a requirement check: each thing the issue asks
  for, marked covered, missing or unclear.

### Upgrading

1. Run `php artisan boost:update` and commit `.claude/skills/` and `.claude/agents/`.
2. In the GitHub org that owns the repo, create two visible teams with exactly these slugs:
   `dev` (write on the repo) and `dev-leader` (maintain). Put the leads in `dev-leader`.
   Without them, step 9 asks the developer who should review.

## v0.6.3 — 2026-10-29

### Added

- `CHANGELOG.md` ships in the package, with every release's upgrade steps. (#31)

### Upgrading

Nothing to do.

## v0.6.2 — 2026-10-23

### Fixed

- `laravel-ci.yml` runs on `ubuntu-24.04`. `ubuntu-latest` moved to 26.04, which has no Playwright
  Chromium and whose apt mirror 404s. (#30)

### Upgrading

Nothing to do. Re-run any job that failed on ubuntu-26.04.

## v0.6.1 — 2026-10-23

### Fixed

- `laravel-ci.yml` runs `php artisan storage:link` before the Tests step when `browser-tests` is on.
  A fresh checkout has no `public/storage`, so browser tests 404'd on storage assets. (#29)

### Upgrading

Nothing to do.

## v0.6.0 — 2026-10-18

### Breaking

- `playbook:check` verifies Claude Code's task agents in `.claude/agents/playbook/` and the routing
  rule in `.claude/rules/playbook/`. **Exit 1** until `boost:update` has run and the files are
  committed. **Exit 2** if either folder is gitignored, or if one of your own agents has the same
  `name` as one of ours.
- The guidelines changed, so agent files are STALE until `boost:update`.

### Added

- Eleven task agents for Claude Code: architect, auditor, data-backfill, data-import,
  data-investigator, debugger, dependency-updater, plan-executor, pr-fixer, pr-reviewer and
  qa-tester. A Claude Code rule says when to hand work to each.
- `php artisan playbook:sync` writes them. `boost:update` and `boost:install` run it for you.
- `config/playbook.php`: `agents.except` opts out of one agent, `agents.enabled` out of all.

### Changed

- Data investigation and backfills may run against staging when the person asking explicitly gives
  it. Production stays off-limits.
- `claude.yml`: `@claude` replies can no longer start task agents.
- Requires `laravel/pint` `^1.17`.

### Upgrading

1. Raise the constraint to `^0.6` and run `composer update jiannius/playbook -W`.
2. Coming from below 0.5? Do v0.5.0's steps first.
3. Run `php artisan boost:update`, then `php artisan playbook:check`, and expect exit 0.
4. If the check reports a clash with one of your agents, opt out of ours or delete yours.
5. Commit `composer.*`, `AGENTS.md`, `.claude/skills/`, `.claude/agents/` and `.claude/rules/`
   together.
6. Teammates restart Claude Code once after pulling, so the new agents folder is picked up.

## v0.5.1 — 2026-10-12

### Added

- `laravel-ci.yml` inputs `parallel`, `processes` and `opcache`, all off by default. Under
  `parallel`, PHP warnings become failures. (#25)

### Upgrading

Nothing to do. Opt in with `parallel: true` and `opcache: true` under `with:`.

## v0.5.0 — 2026-10-09

### Breaking

- Claude Code's guidelines always go to `AGENTS.md`. From Boost 2.10.1, Boost moved them back to
  `CLAUDE.md` whenever that file existed. Playbook now sets
  `boost.agents.claude_code.guidelines_path` itself. (#23)
- Requires `laravel/boost` `^2.10.3`.

### Changed

- Boost's Test Enforcement block is off by default. Playbook's own "Every change ships with a test"
  rule covers it. A repo's own `config/boost.php` still wins.

### Upgrading

1. Raise the constraint to `^0.5` and run `composer update jiannius/playbook -W`.
2. Run `php artisan boost:update`, then `php artisan playbook:check`.
3. If the check exits 2, make `CLAUDE.md` import `@AGENTS.md` and hold no guidelines block of its
   own: step 4 of [docs/adopting.md](https://github.com/jiannius/playbook/blob/main/docs/adopting.md).
4. Commit `boost.json`. Without it a fresh checkout can't run `boost:update`.

## v0.4.2 — 2026-10-07

- Guidelines: check GitHub for an existing or regressed issue before starting work. (#22)

**Upgrading:** run `php artisan boost:update` and commit the agent files.

## v0.4.1 — 2026-10-06

- New skill `jiannius-wrap-up`, to close a session cleanly. (#21)

**Upgrading:** run `php artisan boost:update` and commit `.claude/skills/`.

## v0.4.0 — 2026-09-30

### Added

- `claude.yml`, a reusable workflow that reviews pull requests and answers `@claude`. It is
  switched on by an optional `CLAUDE_CODE_OAUTH_TOKEN` secret, and skips green without one. (#19)
- It only runs once the caller workflow is on the default branch, so the PR that adds the caller
  is never reviewed by it. (#20)

### Upgrading

Raise the constraint to `^0.4`. Nothing else is required. `claude.yml` is opt-in.

## v0.3.3 — 2026-09-26

- `laravel-ci.yml` input `apt-packages`, for extra system packages. Opt-in.

## v0.3.2 — 2026-09-25

- `laravel-ci.yml` input `timeout-minutes`, default 30, so a hung step can't bill for GitHub's 360.
- `laravel-ci.yml` input `full-suite-on-pr`, default `true`. Set it to `false` to run only the
  secret scan and dependency audit on pull requests. Callers that do must also run CI on pushes to
  their integration branch, or merged code goes untested until `main`. (#18)

## v0.3.1 — 2026-09-24

- qa-tester starts from a clean checkout and hands it back.
- Guidelines: name every PR or issue number, never a bare one, and check for a clean tree before
  branching. (#17)

**Upgrading:** run `php artisan boost:update` and commit the agent files.

## v0.3.0 — 2026-09-24

### Breaking

- `playbook:check` can exit 2 on Boost 2.10+. Boost 2.10 writes Claude Code's guidelines to
  `AGENTS.md`, which Claude Code skips while a `CLAUDE.md` exists. The check fails unless
  `CLAUDE.md` imports `@AGENTS.md` and holds no leftover guidelines block. (#16)
- New guideline sections: find the cause before changing code, show evidence before calling it
  done, plan before a change that spans many files. (#15)

### Upgrading

1. Raise the constraint to `^0.3` and run `composer update jiannius/playbook`.
2. Run `php artisan boost:update`, then `php artisan playbook:check`.
3. If the check exits 2, do step 4 of
   [docs/adopting.md](https://github.com/jiannius/playbook/blob/main/docs/adopting.md).

## v0.2.6 — 2026-09-06

- Guidelines: a product repo's README names its product, and never infer a URL.

## v0.2.5 — 2026-09-03

- The moving `v0` ref is a branch, not a tag. Packagist blocked the re-tagged `v0`. `@v0` callers
  are unaffected. (#13)

## v0.2.4 — 2026-09-02

- Guidelines: three wrong claims fixed. The test rule no longer contradicts `jiannius-dev`, no
  longer names `php artisan test` for repos without artisan, and no longer says CI runs on every
  pull request. (#10)
- `docs/adopting.md`: how to put an existing app on the standard. (#9)
- `laravel-ci.yml` scans for committed secrets with gitleaks. (#8)

## v0.2.3 — 2026-09-02

- `laravel-ci.yml` gates on `composer audit --locked` (`check-audit`, default `true`). Only high and
  critical advisories block. (#6)
- Actions moved off the deprecated Node 20 runtime.
- Package CI tests the lowest dependencies too. Boost below 2.4.7 failed, so the floor is now real.

## v0.2.2 — 2026-09-02

- `laravel-ci.yml` explains why a retargeted PR stays red under the base-branch guard: push a
  commit, or close and reopen, to clear it. (#5)

## v0.2.1 — 2026-08-30

### Fixed

- The "Test Enforcement" rule ships in the guidelines. Boost's own block was deleted by every
  `boost:update`. (#3)

### Upgrading

Every repo reports STALE until it runs `php artisan boost:update` and commits the agent files.

## v0.2.0 — 2026-08-30

### Added

- Skills `jiannius-dev` and `jiannius-qa-tester` at `resources/boost/skills/`. (#1)
- `laravel-ci.yml` input `browser-tests`, off by default. (#2)

### Upgrading

1. Raise the constraint to `^0.2`.
2. Skills need a `skills` key in `boost.json`. Listing the package under `packages` is not enough.
   Run `php artisan boost:install` and tick *Agent Skills*.

## v0.1.0 — 2026-08-29

First release: the Jiannius engineering standard as a Boost guideline, `playbook:check`, and the
reusable CI workflows.
