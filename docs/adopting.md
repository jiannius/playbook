# Adopting playbook in an existing app

Six steps, about twenty minutes, plus an optional seventh. Written from doing it to the app skeleton and from surveying the
first host app — every trap below is one a real repo actually had, not one worth guarding against in
principle.

The [specification](playbook-install.md) says *why* the system is shaped this way. This says what to
type.

Adopting it in a Laravel package that is tested with Orchestra Testbench, with no `artisan` of its
own? Skip to [Adopting playbook in a Testbench package](#adopting-playbook-in-a-testbench-package).

## 0. Pre-flight: commands that tell you what you are in for

Run these before starting. They decide which inputs you pass in step 5, and they are much cheaper to
read now than as a red build later.

```bash
php -r 'echo json_decode(file_get_contents("composer.json"))->require->{"laravel/framework"}, PHP_EOL;'
composer audit --locked --format=summary
git check-ignore -v .claude/skills 2>/dev/null || echo 'not ignored — good'
git check-ignore -v .claude/agents .claude/rules .claude/hooks .claude/settings.json 2>/dev/null || echo 'not ignored — good'
git branch -a | grep -E '(^|/)dev$' || echo 'no dev branch'
ls tests/Browser 2>/dev/null || echo 'no browser tests'
grep -A1 '"laravel/boost"' composer.lock | head -2
grep -E '"laravel/(boost|mcp|roster)"' composer.json || echo 'none named in composer.json — good'
```

| What you see | What it means |
|---|---|
| `laravel/framework` below `^13.0` | **Stop.** playbook requires `illuminate/support ^13.0`. Upgrade first; there is no partial adoption |
| Advisories reported | You will want `check-audit: false` for the first PR, plus an issue to clear them |
| `.claude/skills` is ignored | Step 3 is not optional for you. This is the most common finding |
| `.claude/agents`, `.claude/rules`, `.claude/hooks` or `.claude/settings.json` is ignored | Same as above: step 3 is not optional, and the task agents and the push block never reach a clone |
| No `dev` branch | Pass `base-branch: main` in step 5 |
| `tests/Browser` exists | Pass `browser-tests: true`, or the suite dies on `PlaywrightNotInstalledException` |
| `laravel/boost` locked below 2.10.3 | Step 1's `-w` will move it. playbook requires `^2.10.3`; without `-w` you get an older playbook. Boost 2.10.3 or later allows `laravel/mcp` 1.x, so composer usually picks it, and requires `laravel/roster` 1.x. Both are major versions, so expect them in the dry-run |
| `laravel/boost` named in `composer.json` | Remove it in step 1, before the require. `-w` does not move a package your own `composer.json` requires, so a root `laravel/boost` pins you to the version it names |
| `laravel/mcp` or `laravel/roster` named in `composer.json` | `-w` does not move them either. Remove them the same way (Boost brings them back), or use `-W` after the dry-run |
| Your current CI has its own `apt-get install` / "Install X" step | Pass `apt-packages: <names>` in step 5 — the runner doesn't have it either |

## 1. Install the package

Boost arrives with the package — playbook requires `laravel/boost` itself, and pins the version for
the whole fleet. If your `composer.json` also names `laravel/boost` in `require-dev`, **remove it
first**: two root constraints on the same package means this repo, not playbook, decides which Boost
you are on, and `-w` does not move a root requirement. The same goes for `laravel/mcp` and
`laravel/roster` if you name them: Boost brings both back.

```bash
composer remove --dev laravel/boost --no-update   # only if composer.json names it
```

Then dry-run, and run it for real:

```bash
composer require --dev "jiannius/playbook:^0.7" -w --dry-run
composer require --dev "jiannius/playbook:^0.7" -w
```

**Name the constraint.** Left bare, `composer require` can write `"*"` — the first host app got
exactly that — and then any breaking release lands on the next `composer update` without anyone
noticing. Check `composer.json` afterwards and make sure it says `^0.7`, not `*`.

**The `-w` is required, not tidiness.** `composer require` does a *partial* update and cannot move a
package already pinned in your `composer.lock`. If `laravel/boost` is locked below 2.10.3 — the first
host app was on 2.4.6 — composer resolves the newest playbook that tolerates *your* Boost instead of
telling you anything. Dry-run on that repo, the difference is silent:

```
without -w:   Locking jiannius/playbook (v0.2.2)   Installing laravel/boost (v2.4.6)
with -w:      Locking jiannius/playbook (v0.2.3)   Upgrading laravel/boost (v2.4.6 => v2.7.0)
```

You would get an older playbook, miss everything released after it, and keep the Boost version whose
`SkillWriter` drops the trailing newline from every skill it installs — leaving the installed copy as
the packaged one minus its last byte, which `playbook:check` then reports as stale on every run.

**Read the dry-run, and stop on any major bump.** Lowercase `-w` updates Boost and what Boost
requires, nothing else, and leaves your own root requirements where they are. Uppercase `-W` also
updates the dependencies of the packages you named that are root requirements, which is much wider in
practice. In one app `-W` gave 63 updates and 1 removal, including the
framework minor and two major bumps of transitive packages; `-w` gave 23 updates, Boost's chain only,
and was enough. Whatever the dry-run shows beyond Boost's chain, or any major version bump, is a
question for the person who owns the app: stop and ask. Use `-W` only if Boost still won't reach the
floor with `-w` (for example because `laravel/mcp` or `laravel/roster` is named in your
`composer.json` and you want to keep it there), and only after asking.

## 2. Enable it in `boost.json`

Two edits, and the second is the one people miss:

```json
{
    "packages": ["jiannius/playbook"],
    "skills": ["laravel-best-practices", "livewire-development", "pest-testing", "jiannius-dev", "jiannius-qa-tester"]
}
```

Keep any other package your app already lists in `packages`; add `jiannius/playbook` alongside.

A repo that adds the package to `packages` but leaves `skills` empty or absent gets the guidelines
and **silently no skills**, on every `boost:update`, forever, with success reported each time. The
`skills` key is the on-switch, not the inventory — `boost:update` installs whatever it discovers as
long as the list is non-empty. `playbook:check` exits 2 if you get this wrong.

## 3. Stop gitignoring the skills, agents and rules

Check first:

```bash
git check-ignore -v .claude/skills .claude/agents .claude/rules .claude/hooks .claude/settings.json
```

If that prints a rule, fix it. `.gitignore` lines like `/.claude` are common and they break the
entire delivery mechanism: Boost writes the skills, git discards them, and a teammate who clones the
repo gets none of them. The same goes for the task agents in `.claude/agents/` and the routing rule
in `.claude/rules/`, which `boost:update` writes the same way. The QA skill in particular exists to
reach someone who never runs composer.

Ignore only the per-person files:

```gitignore
# Per-person Claude state only. NOT .claude/skills/, .claude/agents/, .claude/rules/,
# .claude/hooks/ or .claude/settings.json — those are committed on purpose, so a teammate who
# only ever runs `git clone` still gets them.
/.claude/settings.local.json
/.claude/worktrees
/.claude/projects
```

`playbook:check` exits 2 on an ignored-and-untracked skills, agents, rules, hooks or settings path. Ignored *and*
force-added is accepted — a tracked file is committed whatever the pattern says.

**Commit `boost.json` too.** If it is ignored, a fresh worktree or CI checkout has none, so
`boost:update` stops at "Please set up Boost with boost:install first" and `playbook:check` has
nothing to read. Check with `git check-ignore -v boost.json`.

## 4. Render and commit

```bash
php artisan boost:update
php artisan playbook:check     # expect: exit 0
```

Then commit every part — the agent files, `.claude/skills/`, `.claude/agents/` with
`.claude/rules/`, where the task agents and their rules land, **and** `.claude/hooks/` with
`.claude/settings.json`, which hold the push block.

**The push block.** `boost:update` adds `.claude/hooks/playbook/block-push.sh` and one `PreToolUse`
entry in `.claude/settings.json`, leaving the rest of that file as it was. From then on a Claude Code
session cannot `git push` to `main` or `dev`; it is told to push its branch and open a pull request.
A repo that works straight from `main` gets the same rule. Restart Claude Code once after it
arrives. It guards against mistakes and is not a lock: [what it does and does not
see](playbook-install.md#3-claudesettingsjson--the-push-block-built).

Boost 2.10 and later send the guidelines to `AGENTS.md` for every agent, Claude Code included, and playbook
requires 2.10.3. Claude Code skips `AGENTS.md` whenever a `CLAUDE.md` exists, so make the one-time move:

1. Move the repo's own constitution from `CLAUDE.md` to **below** the managed block in `AGENTS.md`.
2. Replace the whole of `CLAUDE.md`, old guidelines block included, with the single line `@AGENTS.md`.
3. Run `boost:update` again. The package sets Claude Code's `guidelines_path` to `AGENTS.md` and
   `enforce_tests` to `false` itself, so there is no `config/boost.php` to add. A repo that wants
   different values sets them in its own `config/boost.php`, which overrides the package.

Without those two defaults the move would not hold. From Boost 2.10.1, an unset `guidelines_path`
sends Claude Code's guidelines back to `CLAUDE.md` whenever that file exists, and an unset
`enforce_tests` makes Boost run `php artisan test --list-tests` on every `boost:update`, so its Test
Enforcement block comes and goes. `enforce_tests` is `false` because playbook ships its own test
rule. The reasoning is in [`playbook-install.md`](playbook-install.md#changed-in-boost-210-2026-09-24).

`playbook:check` exits 2 until steps 1 and 2 are done. `boost:update` cannot do them for you.

What the exit codes mean:

| Exit | Meaning | Fix |
|---|---|---|
| 0 | Everything current | — |
| 1 | Stale: agent file behind, or an installed skill missing or drifted | `boost:update`, commit |
| 1 | A task agent or the routing rule is missing, drifted, symlinked or retired | `boost:update`, commit |
| 2 | Misconfigured: no `skills` list, ignored skills path, Boost not set up, or `CLAUDE.md` not importing `AGENTS.md` | Steps 2–4. `boost:update` cannot fix this |
| 1 | The push block's script or settings entry is missing, changed or retired | `boost:update`, commit |
| 2 | A CLASH (one of your own agents has the same `name` as one of ours), or gitignored agents or rules | Opt out of ours or delete yours; stop ignoring `.claude/agents` and `.claude/rules` |
| 2 | A `.claude/settings.json` that is not valid JSON, has `hooks` of the wrong type or is a symlink, or a gitignored push block | Fix the file or stop ignoring it, then `boost:update` |

## 5. Call the shared CI

Replace the body of your test workflow with a call. Keep the **file name and the `name:`** if
anything keys off them — `workflow_run: workflows: [tests]` matches a workflow's *name*, so renaming
it silently stops whatever it triggers, deploys included.

**Actions run only for release PRs**, so the triggers are fixed: no `dev`, and no `schedule`. A pull
request into `dev` is checked by a local run, and a risky one also gets one run started by hand
(`self-check.md` has the list).

```yaml
name: tests

on:
  pull_request:
    branches: [main]
  push:
    branches: [main]   # only where a deploy workflow waits on `tests` through `workflow_run`; otherwise drop it
  workflow_dispatch:   # by hand on a branch: gh workflow run tests.yml --ref <branch>

jobs:
  ci:
    uses: jiannius/playbook/.github/workflows/laravel-ci.yml@v0
    with:
      base-branch: main      # only if this repo has no dev branch
      browser-tests: true    # only if tests/Browser exists
      check-audit: false     # only while clearing existing advisories — with an issue to come back
      # apt-packages: poppler-utils  # only if tests shell out to a system binary the runner lacks
      # parallel: true  # faster suite, but PHP warnings become failures — read the next section first
      # opcache: true  # enable opcache for the CLI; about 13% off one app's suite, no behaviour change
    secrets: inherit
```

Everything else is left at the shared defaults: PHP 8.4, Node 22, MySQL 8.0, `dev` as the
integration branch, assets built, schema checked from empty, `playbook:check` and the secret scan
on, and a 30-minute job timeout. Full input list is in the [workflow's own header](../.github/workflows/laravel-ci.yml).

### Short on CI minutes?

The triggers above are the saving: `tests.yml` runs nothing on a pull request into `dev`. Leave
`full-suite-on-pr` at its default, `true`. Setting it to `false` would make the release PR, the one
automatic full run, skip the suite.

Two opt-in speedups, both off by default:

- `parallel: true` runs `pest --parallel`, one process per CPU (`processes: N` to override).
  Each process gets its own database, `<db>_test_N`, which works because CI connects as MySQL
  root. **It turns PHP warnings into failures**, so a suite that is green serially can go red
  (deprecations are printed but do not fail). Fix the warnings; do not switch it off quietly. A private repo's
  runner has 2 vCPU (a public repo's has 4), so the gain is smaller than on a laptop — on one private app the Tests step went from 580 s to 422 s.
- `opcache: true` enables opcache for the PHP CLI, which the runner leaves off. It measured about
  13% off a Feature-test subset on one app. JIT stays off on purpose.

Delete a separate lint workflow if you have one — `pint --test` runs as a step here, and a second
job costs a whole billed minute to repeat it.

## 6. Open the first PR and read it

Before you push, run `vendor/bin/pint --test`. An old lint workflow often runs plain `pint`, which
rewrites files and never fails, so the app may carry style debt that the shared CI's `pint --test`
step turns into a red first PR. Fix it in a commit of its own.

A PR into `main` starts a run by itself. A PR into `dev` starts none: start one by hand with
`gh workflow run tests.yml --ref <branch>`. GitHub accepts that only once `workflow_dispatch` is in
`tests.yml` on the repo's default branch, so until then the first run is the release PR's.

The run should show these, in this order:

```
Pull request must target <base>   ← skipped when correct
Secret scan                        ← gitleaks, on the tracked tree only
Code style                         ← pint --test
Migrations apply from empty        ← migrate:fresh --seed on MySQL
Tests                              ← the whole suite, on MySQL
Guidelines are current             ← playbook:check
Dependency advisories              ← high and critical block
```

The guard skips a PR whose head is the integration branch, so the release PR (`dev` into `main`)
passes it. Every other PR must target `dev`.

Two failures that are not what they look like:

- **The base-ref guard failing on a correctly-targeted PR.** `github.base_ref` comes from the event
  payload, so retargeting a PR produces no new run and the old one keeps reporting the base it was
  created with. Re-running replays the same payload. Push a commit, or close and reopen. For a PR
  retargeted to `dev`, push a commit: nothing runs on it, so the new head carries no red check.
- **A job that dies in about two seconds having run no steps.** That is GitHub Actions billing on a
  private repo, not your code. Check the run annotation.

## 7. Optional: turn on Claude

Claude reviews each pull request when it opens and answers `@claude` in comments, running in GitHub
Actions on a subscription token. It is off until the token exists: without it the job logs "not
set, skipping" and ends green, so adding the file is safe before anyone switches anything on.

Add `.github/workflows/claude.yml`:

```yaml
name: claude

on:
  pull_request:
    types: [opened, ready_for_review, reopened]
  issue_comment:
    types: [created]
  pull_request_review_comment:
    types: [created]

permissions:
  contents: write
  pull-requests: write
  issues: write
  id-token: write
  actions: read

jobs:
  claude:
    uses: jiannius/playbook/.github/workflows/claude.yml@v0
    secrets: inherit
```

- **The caller must grant those permissions.** A reusable workflow can only narrow what its caller
  gives it. Leave them out and the run fails on its first write.
- **Nothing runs until this file is on the default branch.** Comment events always run from
  there, and the action adds a guard of its own: it skips any run whose workflow file differs from
  the default branch's copy, so a pull request cannot rewrite the workflow and run it with the
  token. The PR that adds this file is therefore never reviewed by it, and neither is any later PR
  that edits it — the run is green, with a "workflow validation" warning in the log. On a repo
  whose pull requests target `dev`, that means Claude starts after the next release to `main`.
- Drafts are skipped. Inputs are in the [workflow's own header](../.github/workflows/claude.yml):
  `model`, `max-turns`, `timeout-minutes`, `review-on-open`, `trigger-phrase`.

To switch it on, three things, in this order:

1. **An org owner installs the Claude GitHub App** on the repo.
2. **The named owner of the seat runs `claude setup-token`.** The seat is theirs and so is the
   token; it is one person's, on purpose.
3. **An org owner adds `CLAUDE_CODE_OAUTH_TOKEN` as an org secret**, limited to the repos that
   person has agreed to cover.

Never a token shared without an owner. The secret is never pasted into chat, an issue or a PR.

## Opting out of a task agent

The push block has no opt-out. The task agents are on for every repo with Claude Code enabled. Three ways to change that:

- **Repo-wide.** In `config/playbook.php` (publish it with
  `php artisan vendor:publish --tag=playbook-config`), set `agents.except` to a list of names, for
  example `['data-import']`, or `agents.enabled` to `false` for none. Run `boost:update`; the
  opted-out files are removed from `.claude/agents/playbook/`. This is not in `boost.json`,
  because an interactive `boost:install` deletes that file.
- **Replacing one.** Opt out of it as above, then commit your own `.claude/agents/<name>.md`
  anywhere outside `playbook/`. Without the opt-out, two agents with the same `name` is a CLASH and
  `playbook:check` exits 2.
- **For yourself only.** Deny `Agent(<name>)` in your own settings. To cap the model they run on,
  set `CLAUDE_CODE_SUBAGENT_MODEL` together with `CLAUDE_CODE_SUBAGENT_MODEL_FORCE=1`.

## Afterwards

- The task agents are in `.claude/agents/playbook/`, with their routing rule in
  `.claude/rules/playbook/`. Each teammate restarts Claude Code once after their first pull: a
  new agents directory, and new hooks, are only picked up at startup.
- The five repo-scoped skills — `jiannius-dev`, `jiannius-qa-tester`, `jiannius-use-cases`,
  `jiannius-wrap-up` and, for Claude Code only, `jiannius-ui-review` — are now in the session for
  anyone working in this repo, from `.claude/skills/`. Running `jiannius-use-cases` is optional:
  say "generate the use cases" to write `docs/use-cases/`, and the qa-tester will test against it.
  The marketplace copies of the first two are retired; anyone who still has them installed can
  uninstall them.
- None of these steps adds a `post-update-cmd` script, so a `composer update` re-runs `boost:update`
  only in an app that already has one (the app skeleton does). Otherwise run `php artisan boost:update`
  after a `composer update` and commit the result. CI catches it when you forget, at the release PR at the latest.
- Anything you turned off in step 5 (`check-audit`, `check-secrets`) is a note to come back, not a
  decision. Put it in an issue.
- A UI review keeps its screenshots in `storage/app/ui-review/`. Laravel's default `storage/app/.gitignore` ignores it; `git check-ignore storage/app/ui-review/x.png` prints the path when it does.
- In Claude Code's default permission mode, a QA run asks for permission for each Playwright tool it uses. To stop that, allow the tools in your own settings: run `/permissions` and add the server's name as the prompt shows it. The `qa-tester` agent runs its own headless Playwright server, so for it add `mcp__playwright`; when you ask to watch QA and the main session runs it, add the Playwright plugin's `mcp__plugin_playwright_playwright`. That is a personal setting; nothing in the repo changes.
- The `qa-tester` agent's browser is headless and closes when the agent finishes, so no Chrome window is left open. To watch a QA run, say so ("QA this where I can see it"): the main session runs the skill with the visible Playwright plugin browser instead. The agent downloads `@playwright/mcp` through `npx` on first use.

## Adopting playbook in a Testbench package

A package has no `artisan`, no `config/` directory and no database worth keeping. Its tests run
under Orchestra Testbench, and its commands run through `vendor/bin/testbench`. Under that binary
`base_path()` is a throwaway skeleton inside `vendor/`, so playbook works out where the repo is
itself ("package mode", described in [`playbook-install.md`](playbook-install.md#package-mode)).
Seven steps, about fifteen minutes. Everything below runs from the package root.

**Needs playbook `^0.7.2`.** v0.7.1 with Boost 2.11 or later deletes `"packages"` from `boost.json`
on `boost:update`, and installs none of the `jiannius-*` skills.

### 0. Pre-flight

```bash
php -v
grep -E '"(illuminate/support|orchestra/testbench|laravel/boost)"' composer.json
git check-ignore -v .claude/skills .claude/agents .claude/rules .claude/hooks .claude/settings.json boost.json AGENTS.md 2>/dev/null || echo 'not ignored — good'
```

| What you see | What to do |
|---|---|
| `php -v` below 8.3 | **Stop.** playbook requires PHP `^8.3`, and `composer require` fails on 8.2. Switch to 8.3 or later first |
| `illuminate/support` below `^13.0` | **Stop.** playbook requires `^13.0`. Upgrade first |
| `orchestra/testbench` missing | Stop. It has to be in `require-dev` already: package mode is the Testbench CLI |
| `laravel/boost` named in `composer.json` | Remove it in step 1: playbook pins Boost |
| Any of the paths ignored | Step 3 is not optional |

### 1. Install the package

```bash
composer remove --dev laravel/boost --no-update   # only if composer.json names it
composer require --dev "jiannius/playbook:^0.7.2" -w --dry-run   # read it; stop on any major bump
composer require --dev "jiannius/playbook:^0.7.2" -w
```

`-w` is required here for the same reason as in an app, and for one more: it moves Boost to 2.11 or
later, the first Boost that writes to a package's own root instead of Testbench's skeleton. On an
older Boost, `playbook:check` and `playbook:sync` stop with exit 2 before writing anything. The advice
for an app applies as written: lowercase `-w` updates Boost's chain and nothing else, uppercase `-W`
updates the rest of the tree, so use `-W` only if Boost still won't reach 2.11 with `-w`, and ask first.

### 2. Create `boost.json` at the package root

```json
{
    "agents": ["claude_code"],
    "cloud": false,
    "guidelines": true,
    "packages": ["jiannius/playbook"],
    "skills": ["jiannius-dev"]
}
```

`skills` must be non-empty, as in an app: it is the on-switch for skills. `cloud` is `false` because
a package has nothing to deploy, and without it Boost defaults to installing its cloud skill.

`boost:update` rewrites this file: it expands `skills` to every skill it installs (one entry became
five in the first package) and reformats the JSON. That is expected: commit what it writes.

### 3. Stop gitignoring the skills, agents and rules

Same rule, same `.gitignore` as [step 3 for an app](#3-stop-gitignoring-the-skills-agents-and-rules):
ignore only the per-person files under `.claude/`, and commit `boost.json`. Add the per-person block
from there (it covers `.claude/worktrees`) even when nothing is ignored today, so nobody commits their
local state later.

### 4. Render and commit

```bash
vendor/bin/testbench boost:update
```

Always `vendor/bin/testbench`, always from the package root, never the skeleton's own `artisan`.
Run from anywhere else, both playbook commands stop with exit 2 and write nothing, because Boost
writes `AGENTS.md` relative to the directory you ran it from.

If the package has a `CLAUDE.md`, make the same one-time move as [step 4 for an app](#4-render-and-commit), now that
`AGENTS.md` exists. `playbook:check` exits 2 until it is done.

1. Move the constitution from `CLAUDE.md` to below the managed block in `AGENTS.md`. If `CLAUDE.md`
   has no Boost block, there is nothing to pick out of it: append the whole file.
2. Replace the whole of `CLAUDE.md` with the single line `@AGENTS.md`.

Then render again and check:

```bash
vendor/bin/testbench boost:update
vendor/bin/testbench playbook:check     # expect: exit 0
```

Commit `boost.json`, `AGENTS.md`, `CLAUDE.md`, `.claude/skills/`, `.claude/agents/`,
`.claude/rules/`, `.claude/hooks/` and `.claude/settings.json`. A package gets the same
[push block](#4-render-and-commit) as an app.

Restart Claude Code in the package once after `boost:update`, as an app's sessions do: new skills,
agents and hooks are only picked up at startup.

### 5. Stay current

Add this to the package's `composer.json`, mirroring an app:

```json
"scripts": {
    "post-update-cmd": "@php vendor/bin/testbench boost:update --ansi"
}
```

Keep any `post-autoload-dump` script already there.

### 6. CI

On the shared workflow, add one input:

```yaml
jobs:
  ci:
    uses: jiannius/playbook/.github/workflows/package-ci.yml@v0
    with:
      check-playbook: true
```

It runs `playbook:check` after the tests, on the highest dependency leg only, and then fails if the
render left those files different from what is committed.

**Run it on one PHP version.** Boost writes the running PHP version into `AGENTS.md` ("running on PHP
8.x"), so with a PHP matrix the check goes red on every leg except the PHP version you ran
`boost:update` with. A package that calls the shared workflow once per PHP version sets
`check-playbook-php` to that version, and the step runs on that call only:

```yaml
jobs:
  ci:
    strategy:
      matrix:
        php: ['8.3', '8.4']
    uses: jiannius/playbook/.github/workflows/package-ci.yml@v0
    with:
      php-version: ${{ matrix.php }}
      check-playbook: true
      check-playbook-php: '8.4'   # the PHP version you run boost:update with
```

Left empty, `check-playbook-php` runs the check on whatever `php-version` the call uses, as before.
A package with its own workflow adds one step after its tests instead, on one PHP version only:

```yaml
      - name: Guidelines are current
        if: matrix.php == '8.4'   # the PHP version you ran boost:update with
        run: |
          vendor/bin/testbench playbook:check
          changes="$(git status --porcelain -- boost.json AGENTS.md CLAUDE.md .claude)"
          if [ -n "$changes" ]; then
            git status -- boost.json AGENTS.md CLAUDE.md .claude
            git diff -- boost.json AGENTS.md CLAUDE.md .claude
            echo "::error::The rendered guidelines differ from what is committed. Run vendor/bin/testbench boost:update locally and commit the result."
            exit 1
          fi
```

Package CI runs `composer update` with scripts, so the `post-update-cmd` from step 5 re-renders the
files in CI before the check runs. That means `playbook:check` alone passes whatever was committed
(one package's CI stayed green with a hand-edited skill until the diff step caught it), so **the
"rendered guidelines differ" step is essential, not optional**: it fails when the render differs from
what is committed in `boost.json`, `AGENTS.md`, `CLAUDE.md` or `.claude/` (changed, deleted or new
files; `composer.lock` is not looked at). A bare `test -z "$(git status --porcelain …)"` does the same
but prints nothing when it fails, which is why the step above prints the status and the diff first.
The usual cause is a new playbook release: run `vendor/bin/testbench boost:update` locally, which the
same `post-update-cmd` does on every local `composer update`, and commit the result.

### What differs from an app, once

- `AGENTS.md` refers to `.ai/rules`, which a package does not have. That reference is Boost's own,
  and it is expected: leave it alone.
- No `config/playbook.php`, so no opt-outs. `vendor:publish --tag=playbook-config` does nothing
  useful in a package.
- Four agents are not installed (`data-backfill`, `data-import`, `data-investigator`, `qa-tester`)
  and three skills are not (`jiannius-qa-tester`, `jiannius-ui-review`, `jiannius-use-cases`). They
  need a served app or a real database. A package's UI is checked in the consuming app's PR. That
  includes Atom, the component library.
- A package gets seven agents, the routing rules, the push block, the guidelines, and the
  `jiannius-dev` and `jiannius-wrap-up` skills.
