# Delivery and enforcement — specification

How the standard reaches a repo, what Laravel Boost already handles, and the four
gaps `playbook` fills.

Status: **adopted and delivering.** Guidelines, `playbook:check`, the five reusable workflows, the
five skills, the Claude Code task agents and the push block exist; the package resolves from Packagist; and the app skeleton installs it and
runs the whole chain in CI. See the README's Status for where each piece stands and what is next.

> **Revised 2026-08-28.** An earlier draft specified a full renderer — agent registry, multi-target
> output, managed markers, idempotency rules. Reading `vendor/laravel/boost` showed most of that
> already exists and is maintained by Laravel. This version rides Boost instead of duplicating it,
> and `playbook`'s own command shrinks to the three things Boost does not do.

## Purpose

`jiannius/playbook` carries the team's standard: org rules, QA / review / audit skills, PR and
issue procedure, and the reusable CI that enforces them.

Delivery is **Laravel Boost's job**. `playbook` ships content in the format Boost already
consumes, and adds only the enforcement Boost lacks.

## What Boost already does

Verified against `laravel/boost ^2.3` as vendored in the app skeleton, 2026-08-28.

**Nine agent targets**, each with a configurable output path — `src/Install/Agents/`:

| Agent | Writes |
|---|---|
| ClaudeCode | `CLAUDE.md` |
| Codex | `AGENTS.md` + `.codex/config.toml` |
| Cursor · Copilot · Amp · Junie · Kiro · Gemini | `AGENTS.md` |
| OpenCode | `AGENTS.md` + `opencode.json` |

```php
config('boost.agents.claude_code.guidelines_path', 'CLAUDE.md')
config('boost.agents.codex.guidelines_path', 'AGENTS.md')
```

Adding Codex support later is a config entry, not code. It is supported today.

**Package guideline discovery, keyed by major version** — `src/Install/GuidelineComposer.php:194`:

```php
$packageGuidelines = $this->guidelinesDir($guidelineDir.'/'.$package->majorVersion());
```

Any composer package can ship `resources/boost/guidelines/*.blade.php` and Boost composes
it into every enabled agent's file. **The component library's package already does this** — 386 lines at
`resources/boost/guidelines/core.blade.php`, live in the vendor directory of every app that
installs it.

**Auto-run on update.** The app skeleton's `composer.json` already carries:

```json
"post-update-cmd": [
  "@php artisan vendor:publish --tag=laravel-assets --ansi --force",
  "@php artisan boost:update --ansi"
]
```

A dependency's own composer scripts never run — only the root package's do — so this entry in the
consuming app is the mechanism. Confirmed: `laravel/boost`'s own `scripts` block contains only its
internal lint and test tasks.

## What playbook therefore does *not* build

- **No renderer for rules.** Ship `resources/boost/guidelines/*.blade.php`, exactly as
  the component library does. `boost:update` delivers it to all thirteen agents.
- **No agent registry.** Boost's is better and maintained by Laravel.
- **No `AGENTS.md` / `CLAUDE.md` symlink.** Boost writes both files independently as separate
  targets with the same composed content. A symlink would conflict — Boost would write through
  the link, then write the target again. *(The earlier draft got this wrong.)*

The underlying finding that motivated the symlink still holds and is worth keeping on record —
Claude Code 2.1.247 does not read `AGENTS.md`:

| Setup | Rule was read |
|---|---|
| `AGENTS.md` alone | **no** |
| `CLAUDE.md` alone | yes |

Boost's `ClaudeCode` agent handles this correctly by writing `CLAUDE.md` directly. No workaround
needed.

### Changed in Boost 2.10 (2026-09-24)

`laravel/boost` 2.10 points **every** agent at `AGENTS.md`, `ClaudeCode` included —
`config('boost.agents.claude_code.guidelines_path', 'AGENTS.md')` — and writes no `CLAUDE.md`
at all. Claude Code does read `AGENTS.md` now (since 2.1.277), but only **when no `CLAUDE.md`
exists**. Every Jiannius repo has one, so after upgrading Boost the guidelines land in a file
Claude never loads, while the old block in `CLAUDE.md` stops being rewritten.

The standard layout from 2.10 on:

| File | Holds |
|---|---|
| `AGENTS.md` | The managed guidelines block, then the repo's own constitution below it. Every agent reads it |
| `CLAUDE.md` | The single line `@AGENTS.md`, and no guidelines block of its own |

`playbook:check` enforces it: when Claude Code's guidelines go anywhere but `CLAUDE.md` and a
`CLAUDE.md` exists, it exits 2 unless that file imports the target and carries no leftover block.
Without that, the staleness check would pass — `AGENTS.md` really is current — while Claude read
a frozen copy.

**2.10.1 changed the default again.** With no `guidelines_path` configured, `ClaudeCode` now
writes to `CLAUDE.md` whenever that file exists, and to `AGENTS.md` only when it does not. That
undoes the layout above on the next `boost:update`: the managed block is appended under the
`@AGENTS.md` line. `playbook:check` does not notice, because the target is `CLAUDE.md` again.

So the package sets `boost.agents.claude_code.guidelines_path` to `AGENTS.md` itself
(`PlaybookServiceProvider::register()`), only when the repo has not set it. A repo's own
`config/boost.php` still wins. This is why playbook requires Boost `^2.10.3`: on anything older,
forcing `AGENTS.md` would also move Claude Code's guidelines on a Boost that was never meant to
send them there. It is also why this shipped as a minor release (v0.5.0). A repo still on the old
`CLAUDE.md` layout now gets exit 2 from `playbook:check` until it does the move in
[adopting.md](adopting.md#4-render-and-commit) step 4.

**`enforce_tests` is set the same way, to `false`.** Left unset, Boost works out whether to write
its Test Enforcement block by running `php artisan test --list-tests`. That command fails in some
environments, so the block comes and goes between runs and `AGENTS.md` changes with it. The value is
`false` rather than `true` because playbook already ships its own test rule, "Every change ships with
a test" (`GuidelinesTest` records why it lives here). With `true`, a repo would carry two test rules;
with `false` it carries one that never changes. A repo that wants Boost's block as well sets
`'enforce_tests' => true` in its own `config/boost.php`.

Two other 2.10 changes the tests had to absorb: package discovery now reads **`composer.lock`**
(through `laravel/roster`), not `composer.json`, and counts only **direct** dependencies —
`require-dev` included, so `jiannius/playbook` as a dev dependency is still found.

## What playbook *does* build

Four gaps, in priority order.

### 1. `playbook:check` — the CI gate

**Boost has no verify or dry-run mode.** Nothing in `src/Commands/` offers one. This is the real
gap, and it is what makes drift enforceable rather than merely discouraged.

```
playbook:check          # verify only; write nothing; exit non-zero if stale
playbook:check --diff   # print the unified diff per agent file
```

Behaviour:

- Compose the guidelines in memory via Boost's `GuidelineComposer`.
- Compare against each enabled agent's `guidelines_path` on disk.
- Verify the **skills** too, per enabled agent, at that agent's own `skillsPath()`: installed at
  all, byte-identical to the packaged source, and **reachable by a clone** — matched by a
  `.gitignore` rule and untracked means Boost writes it and git throws it away.
- Exit `0` — every file matches what Boost would produce now.
- Exit `1` — any file stale. Print the diff and the remedy: `run boost:update and commit`.
- Exit `2` — the check itself failed (unreadable config, missing Boost), **or the repo is
  configured so the skills can never arrive**: no `skills` list in `boost.json`, or an ignored and
  untracked skills path. Distinct from `1` because `boost:update` cannot fix either one.
- Writes nothing, under any circumstance.

The skills half was added after the first host app was surveyed: it had `/.claude` in its
`.gitignore`, which means every skill Boost installs there is discarded on commit and a teammate
who clones gets none of them. Nothing reported that — not `boost:update`, which succeeds, and not
this command, which only looked at agent files. Ignored *and tracked* is accepted, because a
force-added file is committed whatever the pattern says, and a false alarm there teaches people to
stop reading the check.

This ships in the reusable workflow in this same repo, which is why the two live together: the
check and the thing it checks can never disagree about the format.

### 1b. What else the reusable CI must do

`playbook:check` is not the only job in the workflow. Working out how two people run parallel
branches surfaced three more checks, and the useful part was discovering that **most of it belongs
in CI rather than in a written rule.**

| Check | Replaces the rule | Notes |
|---|---|---|
| `migrate:fresh --seed` on every CI run | "whoever merges second must test the combined schema" | Needs a `services:` database in the job |
| PR base branch is `dev` | "branch off dev" | One `if: github.base_ref != 'dev'` guard |
| Branch is current with `dev` | "pull dev daily" | GitHub branch protection setting — no code at all |
| `gitleaks` on the tracked tree | "never commit a secret" | Runs **first**, and `--redact` so a finding is not reprinted into a log more people can read |
| `composer audit --locked` | "keep dependencies patched" | Runs **last**; only high and critical block |

The last two came later than the rest and both landed with a decision worth recording.

**The secret scan reads the index, not the working directory.** Pointed at the working directory it
reads `vendor/`, `storage/`, `.env` and any local worktree — on the first host app surveyed that was
195 findings, every one in a file git never sees. Exporting the index with `git checkout-index`
gives the same answer in CI and on a laptop and asks the question that matters: is there a secret in
the tree a clone receives. Agent-managed skill directories are excluded, because they arrive from
packages and Boost's own `laravel-best-practices` skill carries a `STRIPE_SECRET=sk_live_abc123`
example that would otherwise fail every repo in the fleet.

**The advisory gate blocks on high and critical only.** Every severity would put the fleet red on
someone else's release schedule, for something the PR under test did not cause, and a gate people
learn to ignore enforces nothing. Lower severities print on every run. Both checks have an input
(`check-secrets`, `check-audit`) for a repo mid-remediation — with the understanding that switching
one off is a note to come back, not a fix.

The migration one is the reason this section exists. When two branches each run only *their own*
migrations against *their own* database, the combined schema is untested until both land — and
`migrate:fresh` replays in **filename timestamp order**, which need not match merge order. A branch
can pass in isolation and still break a fresh rebuild once the other's migration sits ahead of it.

Stated as a rule, that is something people forget. Stated as a CI job it cannot be forgotten,
because CI always starts from an empty database and runs the whole set in order. Rung 5 beats
rung 1 whenever the check is mechanisable — see "The enforcement ladder".

Since Actions run only for release PRs (below), CI sees the combined set at the release pull request.
The self-check merges the latest `dev` into the branch before the review and the local run on a pull
request into `dev`, so they see what `dev` will become.

### 1c. The workflows, as built

Five files in `.github/workflows/`. Consumers **call** them, never copy them.

| File | Trigger | For |
|---|---|---|
| `laravel-ci.yml` | `workflow_call` | Applications. One job, `ci`; the base-ref guard is its first step |
| `package-ci.yml` | `workflow_call` | Packages — Testbench, no artisan. Matrixes lowest/highest deps |
| `ci.yml` | push + PR | playbook's own CI, calling `package-ci.yml` — dogfooding |
| `major-ref.yml` | `v*.*.*` tag push | Moves the major **branch** (`v0` today) to the new release |
| `claude.yml` | `workflow_call` | Claude on a subscription token: reviews each PR when it opens, answers `@claude`. Skips green without the token. playbook runs it on itself via `dogfood-claude.yml` |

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
    secrets: inherit
```

**Actions run only for release PRs** (no triggers on `dev`, no `schedule`). Private repos meter
against the free allowance, and every pull request already gets a full local run on its final head
before it merges. The trade-off, accepted: a break that only shows on GitHub's runner surfaces at the
release PR, except on a risky pull request into `dev`, which gets one run started by hand.

**Keep the calling file's `name:` when replacing an existing workflow.** A `workflow_run` trigger
matches on the *name* of the workflow that ran, not its filename. An app whose `deploy.yml` says
`workflow_run: workflows: [tests]` stops deploying the moment the caller is renamed — and it fails
silently, because a trigger that never fires reports nothing. The app skeleton is exactly this
shape. Replace the contents of `tests.yml`, leave `name: tests` alone.

Inputs on `laravel-ci.yml`, with defaults: `php-version` (8.4), `node-version` (22),
`base-branch` (dev), `database` (mysql), `mysql-version` (8.0), `build-assets` (true),
`browser-tests` (false), `check-schema` (true), `check-playbook` (true), `check-secrets` (true),
`check-audit` (true), `full-suite-on-pr` (true), `apt-packages` (empty), `parallel` (false),
`processes` (0, one per CPU), `opcache` (false) and `timeout-minutes` (30). A repo not yet
onboarded to playbook sets `check-playbook: false` rather than failing every build. `parallel` and
`opcache` are opt-in speedups; `parallel` turns PHP warnings into failures, so see "Short on CI
minutes?" in [adopting.md](adopting.md) before setting it.

**`browser-tests` defaults false, and an app with `tests/Browser/` must turn it on.** Pest's
browser plugin drives a real Chromium, which the runner does not have; without the download the
suite dies on `PlaywrightNotInstalledException`. It is off by default because the download is slow
and most repos gain nothing from it — but the failure mode for forgetting it is loud and immediate,
which is the right way round. It also implies `npm ci` even when `build-assets` is false, since the
`playwright` CLI comes from the project's own devDependencies.

This is the one input where the reusable workflow is not yet a drop-in replacement for a
hand-rolled `tests.yml`: the app skeleton has browser tests, so its swap depends on this.

**On the database. CI runs MySQL by default.**

A first pass defaulted to sqlite, because the app skeleton's `.env.example` sets
`DB_CONNECTION=sqlite` and its CI runs no service. That was wrong for this fleet: the apps are
MySQL in production — every app checked sets `DB_CONNECTION=mysql` — and
future projects will be too unless genuinely small. **A suite that only ever passes on sqlite
proves less than it appears to**, and the driver gap is exactly where migration DDL breaks.

So the `ci` job attaches a `mysql:8.0` service and points Laravel at it. That works without
touching `.env` because Laravel builds its env repository with `->immutable()`
(`Illuminate\Support\Env::getRepository`), so a variable already in the real environment is
never overwritten by `.env` — exporting `DB_*` via `$GITHUB_ENV` therefore wins. Verified
against the installed framework, not assumed.

Two consequences worth knowing:

- **The service is unconditional.** GitHub Actions cannot attach one behind an `if:`. A project
  running `database: sqlite` pays a few seconds for a container it never connects to. Cheaper
  than maintaining two near-identical jobs.
- **Tests run on MySQL too, not just the migrations.** That is the point, but it is also the
  one change that could surface latent failures in an existing repo whose suite quietly assumed
  sqlite. Those are real bugs rather than CI noise — though a repo mid-migration can set
  `database: sqlite` to defer them.

**`claude.yml` is switched on by a secret, not by a release.** Four decisions are load-bearing.

- **The token gate.** `CLAUDE_CODE_OAUTH_TOKEN` is an optional secret. When it is missing the job
  logs "not set, skipping", skips the action steps and ends green, so the workflow can be called
  from a repo before anyone owns a token and starts working the moment the secret is added. The
  gate is a step because the `secrets` context is not available in a job-level `if:`; the job-level
  `if:` uses only `github.event` and `inputs`, so an ignored event (a comment without `@claude`, a
  draft PR) never starts a runner. This is the first `secrets:` declaration in any playbook
  workflow — naming it is what lets a caller leave it out.
- **Whose seat.** The token is a subscription seat, and a seat belongs to one person. It is made by
  that named owner with `claude setup-token` and added as an org secret limited to the repos they
  chose. It is never a token shared without an owner. `github_token` is not passed, so the action
  acts as the Claude GitHub App and CI still runs on the commits it pushes.
- **One reviewer, and it is Anthropic's.** The review step runs the official `code-review` plugin
  instead of a prompt of ours. Jiannius rules reach it through each repo's own `CLAUDE.md` /
  `AGENTS.md`, which this package already fills. An earlier idea kept `pr-reviewer` and
  `/code-review` side by side; they duplicated each other, so there is one. That decision is about
  CI. In a session, `pr-reviewer` is a shipped task agent.
- **No task agents in `@claude` mode.** The reply step passes `--disallowedTools "Agent"`. A repo's
  `.claude/agents/` pin their own models, and a mention must not start an Opus agent on the CI
  seat. The review step is unchanged. This reaches every `@v0` caller as soon as `v0` moves.

The two modes use two separate action steps, each with its own `if:`, because the action chooses
its mode by whether `prompt` is present and an empty string is not something to lean on.

**`major-ref.yml` is the ladder applied to ourselves.** Consumers pin a major ref while composer
resolves semver, so every release needs two refs and the moving one is exactly what a person
forgets. It is not written as a rule anywhere; it is a workflow that fires on the semver tag.

**It moves a branch, not a tag, and the distinction is load-bearing.** This repo is a composer
package *and* a provider of reusable workflows, and a moving `v0` tag serves the second while
breaking the first. Packagist reads any tag that parses as a version — `v0` parses, as the stable
version `0.0.0.0` — and stable versions there are immutable by policy, so that a published release
cannot silently swap its contents under the people who installed it. Every re-tag was therefore
rejected with *"an attempted update to version v0 blocked"*, and the package-side `v0` sat frozen at
the first commit it ever pointed at until it lost its source and dist references altogether. The git
tag moved regardless, so `uses: ...@v0` was always correct; only the composer view was wrong. A
branch is the honest shape for a ref meant to move: Packagist maps it to a mutable dev version, and
GitHub resolves `@v0` for a branch exactly as for a tag, so no consumer changes a line.

### 2. Skills — built

Two skills moved in from the internal plugin marketplace because they are useless outside a repo:
`jiannius-dev` (changing an existing Laravel project) and `jiannius-qa-tester` (setting up a
PR on Herd and browser-testing it). Both now live at `resources/boost/skills/<name>/SKILL.md`.

`jiannius-wrap-up` (closing a session cleanly) is a third skill, written for the package directly;
it has no marketplace copy.

`jiannius-use-cases` (generating an app's `docs/use-cases/` from its code and issues, and a page to
read them) is a fourth, also written for the package directly, with no marketplace copy.

`jiannius-ui-review` (a review of a PR's UI changes on a private claude.ai page) is a fifth, also written here. It works only in Claude Code, and still ships through Boost, as `jiannius-wrap-up` does. Shipping it Claude-only would mean playbook writing into `.claude/skills/`, which Boost manages, for one file.

It runs on the main thread and sets no `model`, `effort` or `allowed-tools`. A skill's model and effort last only the turn that invokes it, and a review spans many; the cost sits in `qa-tester` and `pr-fixer`. A normal QA run takes only "after" screenshots. "Before" shots need the PR's merge base with the base branch built, so they are taken only when someone says yes to a review. While a review is open, one status comment on the PR carries the page link and the words to resume with. A screen that is new in the PR has no "before" to take: the manifest marks it `new`, the page shows a "New in this PR" placeholder, and when every screen is new the before-only run is skipped and the question changes to "This adds new screens — review them?".

Verified on Claude Code 2.1.306 with artifact runtime contract 0.2.88, in a dry run on 2026-10-21 (a dummy PR on the app skeleton, changing the dashboard welcome heading and stat cards):

- In default mode, starting an agent did not prompt in the dry run (Claude Code 2.1.306), so the skill needs no `allowed-tools`.
- Each page publish prompts once.
- A skill Claude starts itself prompts once.
- A qa-tester round prompts about five times, mostly for Playwright.
- Images published as supporting `files` render at both widths.
- Comment pins survive a republish that appends a round and collapses the previous one.
- A thread's anchor starts with the figure's id.
- The status comment edits in place with `gh api -X PATCH`.
- A publish arms automatic comment replies, which run in the background without the skill's rules;
  one called a screenshot "approved". The page's buttons reach the session only through that watch,
  so the skill keeps it on while the review waits for the person and stops it when the review
  closes. A comment that wakes the session arrives after an automatic reply is already in the
  thread, and is acted on only if it is a command that passes the skill's checks (the session then
  resolves the thread and posts no second reply); any other comment is feedback, read at the next
  round.

**The QA-composer question is closed.** The worry was that a QA person without `composer install`
would never see a skill shipped in `vendor/`. `SkillWriter::writeNonCustomSkill()` copies the skill
directory out of `vendor/` into `.claude/skills/<name>/` — a committed path, so a plain `git clone`
carries it. And the QA job opens with `composer install` and `npm run build` to get the PR onto
Herd, so anyone who can do the work has composer regardless. The dependency to preserve is that
**`.claude/skills/` must stay committed, not gitignored**.

Both stayed in the marketplace until the package was installable and installed, so nobody was left
with neither. Those copies are now retired (claude-plugins PR #10); this package is the only home of both.

The other eight internal plugin marketplace skills stay where they are. Composer is repo-scoped; the
marketplace is user-scoped and therefore the superset. See the README's second routing
question.

**What `jiannius-dev` gained on the way in.** Only the parts of parallel work that a check
cannot make for you — everything mechanisable went to CI above:

- **When to run two branches at once, and when to stagger.** Parallel is fine when the features
  touch different domains. Stagger when they share hot files or, especially, the same tables. In
  one of our apps, 23 of its 32 migrations landed in a single 90-day window, with churn
  concentrated in a handful of shared files — that profile favours staggering. A quieter
  repo tolerates parallelism better, so this is judgement, not a rule.
- **The worktree recipe.** A second worktree gets no `vendor/`, no `node_modules/` and no `.env`
  (roughly 300 MB and two installs on a typical app), and needs its own `DB_DATABASE` so one
  branch's migrations do not move the other's schema underneath it. Worth shipping as a setup
  script rather than as instructions.
- **Two agents do not share context.** Two Claude sessions on two branches each build their own
  view of the codebase and drift in approach, not only in code. The external standard is what
  keeps them consistent — they follow the same conventions without either knowing the other
  exists. That is a reason the standard has to arrive from outside the session, not a nice-to-have.


**Correction, 2026-08-28.** An earlier draft claimed Boost's only skill source was
`src/Skills/Remote/GitHubSkillProvider.php`. That was wrong — it missed
`Composer::packagesDirectoriesWithBoostSkills()`, which is consumed by both
`Install/ThirdPartyPackage.php:28` and `Install/SkillComposer.php:96`.

**Boost discovers skills shipped inside composer packages, at `resources/boost/skills/`.**
Verified against `laravel/boost 2.7.0` by calling the scanner directly:

```
guidelines discovered: …/vendor/jiannius/playbook/resources/boost/guidelines
skills discovered:     …/vendor/jiannius/playbook/resources/boost/skills
```

So skills need **no copy command and no GitHub repo** — drop them in the directory. The three
options this section used to weigh (a GitHub skill repo, a `playbook:install` copier, or folding
the content into the guidelines as prose) are all moot, and are no longer under consideration.

**One wiring trap, verified against 2.7.0.** Shipping the directory is necessary but not
sufficient — **skills are opt-in per repo, and the opt-in is not `packages`.**

`UpdateCommand` computes `$hasSkills = ! --ignore-skills && ($config->hasSkills() || is_dir('.ai/skills'))`,
and `Config::hasSkills()` is just `getSkills() !== []` reading the `skills` key of `boost.json`.
That key is only ever written by `InstallCommand`, and only when the operator ticked **Agent
Skills** in the install prompt (`setSkills($this->installedSkillNames)` — it stores the list of
installed skill names, which `SkillWriter::sync()` later diffs to evict stale ones).

The consequence: a repo that lists `jiannius/playbook` under `packages` but has an empty or absent
`skills` key gets the guidelines and **silently no skills**, on every `boost:update`, forever. It
is not an error — `boost:update` reports success. The app skeleton's `boost.json` is in exactly
that state today: `packages` names only the component library, and there is no `skills` key at all.

So the skeleton wiring is two edits, not one: add `jiannius/playbook` to `packages`, **and** seed a
non-empty `skills` list (or make "run `boost:install` and tick Agent Skills" an onboarding step).

**`playbook:check` now guards this**, exit `2`, because the failure is otherwise invisible in every
repo it hits: the guidelines arrive and look right while the skills silently never do.

**Authoring constraint: no `#` comments inside fenced code blocks in a `SKILL.md`.**
`SkillWriter::copyFile()` pushes every `.md` through `MarkdownFormatter::format()`, so what lands
in `.claude/skills/` is *reformatted*, not copied byte-for-byte. That formatter's heading rule is

```
preg_replace('/(#{1,4} .+)\n(?!\n)/m', "$1\n\n", $content)
```

— unanchored, and with no notion of code fences. A line like `composer install  # if PHP deps
changed` therefore looks like a heading, and the installed copy gains a blank line the source
never had; a six-line block of commented shell commands comes out double-spaced. Verified against
`laravel/boost 2.7.0`, and worth reporting upstream.

Put the explanation in a table beside the block instead — it reads better anyway. `SkillsTest`
asserts the installed copy is byte-identical to the source, so a reintroduced `#` comment fails
CI here rather than quietly degrading what teammates get.

### 3. `.claude/settings.json` — the push block, built

A Claude Code session in a repo on playbook cannot `git push` straight to `main` or `dev`. It is a
`PreToolUse` hook on the Bash tool: it reads the command before it runs, refuses it when the push
goes to `main` or `dev`, and says to push the feature branch and open a pull request instead. A
repo that works straight from `main` gets the same rule, and so does a package: a pull request is
the way there too.

**What is rendered where.** `playbook:sync`, and so `boost:update`, writes two things wherever
Claude Code is enabled in `boost.json`. Both are committed.

- `.claude/hooks/playbook/block-push.sh`, a managed directory like the agents' (see 4). The script
  is bash and git only, so it needs nothing installed.
- One group under `hooks.PreToolUse` in `.claude/settings.json`, with the matcher `Bash`. Its
  command runs the script through `$CLAUDE_PROJECT_DIR`, so a session standing in a subfolder is
  covered. It does nothing when the script is missing, and never exits non-zero when the script is
  broken, because a hook that exits 2 blocks every Bash command.

There is no opt-out: neither `agents.enabled` nor `agents.except` applies to it.

**What happens to the hooks and settings already there.** The file is the project's own, so it is
spliced as text and never re-encoded: its other keys, its own hooks (a `PreToolUse` group on `Bash`
included), its permissions, indentation and line endings stay byte for byte, and ours is appended
as its own group. An altered copy of ours, meaning any other hook that runs that script, is
replaced. A file that is not valid JSON, is not an object, has `hooks` or `hooks.PreToolUse` of the
wrong type, or is a symlink is reported and never written.

**What it refuses.** `main` and `dev` only: not `master`. A refspec that lands on either (`main`,
`HEAD:main`, `+main`, `--delete dev`), `--all`, `--branches`, `--mirror`, the matching refspec `:`,
and a bare push or `HEAD` from `main` or `dev`, or a bare push from a branch whose upstream is one
of them. `--dry-run` is treated the same. Push text inside a quoted string or a heredoc body is read
as text, so a commit message can name one; `$(…)` inside double quotes is still read as a command. It
follows `cd` and `git -C`. When it cannot tell where a push goes (a variable or substitution in the
remote or refspec, an unknown directory, a `git checkout` or `git switch` earlier in the command), it
lets the command through and says so. It only ever refuses or stays out of the way: it never approves
a command, so permission prompts are unchanged.

**No deny rules.** A `permissions.deny` pattern cannot see the current branch or its upstream, so it
cannot judge a bare `git push`, and it cannot say "open a pull request instead". playbook writes
none, and the project's deny list stays its own.

**A seatbelt, not a lock.** It guards against mistakes. A push made by a script, a git alias,
`bash -c`, behind a command such as `timeout` or `xargs`, or through the GitHub API is not seen, and
neither is one from another editor or a terminal. It also reads shell text simply: a push after a
`$'…'` string holding an escaped quote, or after a heredoc closed as `EOF)` on one line, is missed.
So is one that bash runs from inside text: in backticks inside double quotes, or in backticks or
`$(…)` inside a heredoc whose delimiter is not quoted (`<<EOF`). A person who means to push to `main`
or `dev` types the command there. It binds Claude Code only, a hook is inert until the folder is
trusted, and anyone with commit access can edit the settings file. A rule that has to hold for
everyone belongs in branch protection and CI.

**What `playbook:check` verifies.**

| State | Row | Exit |
|---|---|---|
| Claude Code not enabled in `boost.json` | skipped | 0 |
| The script is absent | MISSING | 1 |
| The script differs from its source, or it or its directory is a symlink | STALE | 1 |
| Another file in `.claude/hooks/playbook/` | RETIRED | 1 |
| The settings entry is missing or changed | STALE | 1 |
| `settings.json` is one sync cannot edit (see above) | BROKEN | 2 |
| The script or `settings.json` is gitignored and untracked | IGNORED | 2 |

**Restart Claude Code once** after the first pull: hooks are read at startup.

#### Other hooks, not built

The mechanism takes more. A hook is an event, an optional matcher and a shell command, and the
command is vendor-neutral, so its logic belongs in something three things can call: the Claude Code
hook (fast feedback mid-session), a git `pre-commit` (any editor, or none) and CI (the actual gate).

| Candidate | Verdict |
|---|---|
| `SessionStart` staleness nudge — "agent files stale, run `boost:update`" | **Keep.** In-session speed; CI stays the gate, at the release PR |
| `PreToolUse` block prod commands — deny `migrate` / `db:*` on a non-local connection | **Keep**, though the real control is not having production credentials on dev machines |
| `PostToolUse` lint the edited file | → git `pre-commit`. Covers everyone; the hook is only faster |
| `PreToolUse` secret guard | → `gitleaks` in CI + `pre-commit`. Portable and better. **The CI half is built** — see 1b; the pre-commit half is not |

### 4. Task agents — built

Eleven Claude Code subagents (architect, auditor, data-backfill, data-import, data-investigator,
debugger, dependency-updater, plan-executor, pr-fixer, pr-reviewer, qa-tester) and one rule that
says when to hand work to each. Each agent pins its own model and effort, which is the reason to
ship them at all.

**Why playbook writes these files itself.** Boost has no subagent support, and `vendor/` is inert
(verified: a skill in `vendor/…/skills/` is not listed by Claude Code while an identical one in
`.claude/skills/` is). The files have to be copied into the repo, so playbook does the copying.

**Where they live.**

- **Sources** are in `resources/claude/agents/` and `resources/claude/rules/`. Not under
  `resources/boost/`, which is Boost's discovery namespace: a file there would be picked up by
  Boost's scanner as something it should render.
- **Targets** are `.claude/agents/playbook/` and `.claude/rules/playbook/`. The directory is the
  managed boundary, on the same model as Boost's `.ai/rules/boost/`: everything inside is
  playbook's and is rewritten or removed to match the package, and everything outside belongs to
  the project and is never written or removed. Sync does not follow a symlink to get around that: if
  a managed directory is a symlink, or sits under one that leads outside `.claude/`, sync touches
  nothing, warns "left alone", and `playbook:check` reports it STALE until it is a real directory.
- **The files are regular copies, not symlinks.** As observed on Claude Code 2.1.301, a symlinked
  file in `.claude/rules/playbook/` was not loaded, while regular files were. Sync writes regular
  files and replaces any symlink it finds at a target path.

**How they get there.** `php artisan playbook:sync` writes them. `boost:update` and
`boost:install` run it when they finish, through a `CommandFinished` listener, so nothing is added
to `post-update-cmd`. The listener has four rules, each there because of something observed:
`CommandFinished` fires for more than `boost:update`. During `composer run-script post-update-cmd`
it also fired for `test` (exit 1), from Boost's own `artisan test --list-tests` subprocess, and for
`vendor:publish`.

1. Match the command name exactly: `boost:update` or `boost:install`, no prefix or pattern.
2. Act only on exit code 0.
3. Be re-entrant-safe: a static flag stops a nested event from starting a second sync.
4. Call the sync service directly, never `Artisan::call()`, which would start nested command events.

A failure in the sync prints one error line and does not fail `composer update`;
`playbook:check` in CI catches whatever is missing, at the release PR at the latest.

**What `playbook:check` verifies.** The agents and the rule, from the same `AgentCatalog` the
writer reads:

| State | Row | Exit |
|---|---|---|
| Claude Code not enabled in `boost.json` | skipped | 0 |
| `agents.enabled` is false and nothing is installed | disabled | 0 |
| The package ships no agents | broken | 2 |
| A file is absent | MISSING | 1 |
| A file differs from its source | STALE | 1 |
| A managed file is a symlink | STALE, "Claude Code does not load symlinked project files" | 1 |
| A managed directory is a symlink, or resolves outside `.claude/` | STALE, "Replace it with a real directory" | 1 |
| A file in a managed directory that is not expected (retired, opted out, or anything when disabled) | RETIRED | 1 |
| A project agent has the same frontmatter `name` as one of ours | CLASH | 2 |
| A managed path is gitignored and untracked | IGNORED | 2 |
| An opted-out name with a project file present | overridden by the project | 0 |

Identity comes from the `name` in the frontmatter, not the path, and when a project agent and a
user agent share a name the project copy wins (both observed on Claude Code 2.1.301). So a project file
anywhere under `.claude/agents/` with the same `name` as one of ours is a real clash, and is why
the check reads frontmatter instead of comparing filenames.

**Opting out.**

- **A repo:** `config/playbook.php` carries `agents.enabled` (false renders nothing, removes the
  managed directories and checks nothing) and `agents.except` (a list of agent names). The push
  block is the exception to both: it has no opt-out, so it is still written and checked. Neither
  setting is in `boost.json`, because an interactive `boost:install` deletes that file.
- **One person:** deny `Agent(<name>)` in their own settings.
- **A model cap:** set `CLAUDE_CODE_SUBAGENT_MODEL` with `CLAUDE_CODE_SUBAGENT_MODEL_FORCE=1`.
- **Removing `claude_code` from `boost.json`** stops the sync and the check, but does not remove
  what was already written: the agents, the rules and the push block stay in `.claude/` until someone
  deletes them by hand.

**Overriding one agent.** Opt out of it in `config/playbook.php`, then commit your own
`.claude/agents/<name>.md` anywhere outside `playbook/`. The check reports it as overridden by the
project rather than as a clash.

**The routing rule is Claude-only.** `.claude/rules/playbook/task-agents.md` is the table of which
agent takes which task. There is no `AGENTS.md` version and no agent set for other tools; see the
exception recorded under "Settled". It also carries one paragraph for after a QA report: when the report ends with `UI changes: yes — N after screenshots in <dir>, manifest <file> (M new screens)`, the main session asks once, "This involves UI changes — review it?", before starting `jiannius-ui-review`; with a coordinator running, the coordinator decides instead and the person is not asked. That lives in the rule, not the skill, because the rule is always loaded and the skill is not.

**The self-check rule is Claude-only too.** `.claude/rules/playbook/self-check.md` is the short form of `jiannius-dev` step 8: every pull request gets `pr-reviewer`, `qa-tester` when it touches the UI, a green build (CI on a PR into `main`; a local run on a PR into `dev`, plus one run by hand when it is risky) and a `## Self-check` section in its description before anyone is told it is ready. It is a rule rather than only a skill because the rule is always loaded and the skill is not, and a skill that does not load is how the self-check got skipped. Task agents report back instead of running it. There is no CI check for it yet; this is the rule alone, to see how it goes.

**The coordinator rule is Claude-only too, and optional in use.** `.claude/rules/playbook/coordinator.md` is for a repo session that has a coordinator session, found with `ListAgents` as the one session named `coordinator` or starting `coordinator-`. With none, or more than one, it says to ask and report to the person, as before. A coordinator message assigns work; it is never the person's consent. The one thing a coordinator can approve on a run gate `hold` is a dependency install, and only for a person who allowed it in their own `~/.claude/CLAUDE.md`, with a line such as ``- The coordinator may approve dependency installs on a run gate `hold`, and merge those pull requests into `dev`, as the playbook rules describe.`` Without the line nothing changes. What qualifies, and what stays the person's, is in the rule under *Dependency installs on a `hold`*. The rule also says who merges what: agents push only feature branches, the coordinator merges a PR into `dev` once the self-check is clean, the run gate is clear and QA has passed (a `hold` PR only as that section allows), and only a person merges into `main`.

**The run gate is a script first, a reader second.** `bin/run-gate <n>` (or `<base>...<branch>`) lists the changed files and matches them against the `GATE_GROUPS` list at its top. With no match it prints `Run gate: clear at <sha>` and no model has to work out the gate; reviewing someone else's pull request still means reading its diff. A match prints `needs review` with the files, which `pr-reviewer` then reads; any doubt (a `gh` error, an empty or cut-short list, a head that moved, a base that is not `dev`, `main` or `master`) prints `hold`, and `pr-reviewer` does the step by hand. It is a standalone PHP file that loads no autoloader and checks nothing out, and only a trusted copy is run (the one installed in a main clone that is on the default or integration branch, or in this repo the default branch's), so a PR cannot clear itself with its own copy. It goes by file names. Ordinary app code also runs when artisan boots, tests run or the app is served, and so does any file named in composer's `autoload.files`, imported by the Vite config, or loaded by a CSS `@plugin`/`@config` line. A clear does not cover those; the diff review does. Nor does it see a file that a composer or npm script runs from outside the groups.

**The gate line is the contract.** `pr-reviewer` ends its report with `Run gate: clear at <sha>` or `Run gate: hold at <sha> — <files>`, after reading the changed files that run on install, build or boot. `qa-tester`, the `jiannius-qa-tester` skill and `self-check.md` refuse to install, build, migrate or serve a PR without a clear gate for its current head, or the person's yes (or a coordinator's, for the dependency installs the coordinator rule describes). The gate decides that the diff has been read closely enough to run. It does not make running safe: the PR's code still runs with the machine's access. The core guideline "Code you did not write runs with your access" carries the principle to every agent and editor.

**Data agents and staging.** `data-investigator` and `data-backfill` may run against staging, only
when the person who asked for the task explicitly gave it. Production stays banned. The core guideline carries the
same sentence, so the guideline and both agents change together.

**Each teammate restarts Claude Code once after the first pull.** A brand-new agents directory is
only picked up at startup.

## Package mode

A Laravel package tested with Orchestra Testbench has no `artisan`, no `config/` directory and a
`base_path()` that points into a throwaway skeleton under `vendor/`. Playbook v0.7.2 adds a mode for
it. How to adopt is in [`adopting.md`](adopting.md#adopting-playbook-in-a-testbench-package); this
is why it is built the way it is.

**The repo is not `base_path()`.** Under `vendor/bin/testbench`, Testbench boots a skeleton in
`vendor/orchestra/testbench-core/laravel` and sets `base_path()` to it. The package itself is the
Testbench *working path*. Until v0.7.2 every read and write here went through `base_path()`, so the
agents, rules and skills landed in `vendor/` and vanished on the next install, and `playbook:check`
read the same wrong place and could pass while the repo had nothing committed. One helper,
`Jiannius\Playbook\Support\Repo`, now answers "where is the repo", and every path in `src/` goes
through it. It returns `base_path()` in an app and Testbench's working path in a package.

**Detection is the CLI, not the library.** Package mode is on only when the `TESTBENCH_CORE`
constant is defined, which only the `vendor/bin/testbench` binary does. Having `orchestra/testbench`
installed is not enough: many apps require it in `require-dev`, and under `php artisan`, Pest or
`post-update-cmd` they stay apps. Boost 2.11 keys its own paths off the same test, so the two always
agree on where the repo is. The suite runs as an app with Testbench installed, and a test asserts
that.

**Boost 2.11 does the writing; playbook fixes one binding.** From 2.11.0, Boost writes `boost.json`,
`.claude/skills/` and `AGENTS.md` to the package root under Testbench. One gap remains:
`laravel/roster` registers after `laravel/boost` and rebinds a plain `ProjectManager` over Boost's
Testbench-aware one, so discovery scans the skeleton and finds no package. Run unpatched,
`boost:update` then drops `"packages"` from `boost.json` and removes the `jiannius-*` skills. The
provider extends the binding back to Boost's own `TestbenchProjectManager`, only in package mode and
only when the class exists. It does nothing once Boost fixes the order.

**Older Boost refuses.** Before 2.11, Boost writes `boost.json` and the skills into the skeleton.
`playbook:check` and `playbook:sync` stop with exit 2 in a package on such a Boost, and also when run
from outside the package root. playbook's own Boost floor stays at `^2.10.3`, so that apps are not
held back by a patch release; the floor can rise at the next minor and the refusal can go with it.

**What a package skips.** A package has no config file, so there is no opt-out, and the skip is
fixed: four agents (`data-backfill`, `data-import`, `data-investigator`, `qa-tester`) and three
skills (`jiannius-qa-tester`, `jiannius-ui-review`, `jiannius-use-cases`). Each needs a served app
or a database holding real data. The agents use the existing `agents.except` mechanism and the skills
use Boost's `skills.exclude`, so `playbook:check` reads the same lists the writers do. Leftover agents and rules from
an earlier install are removed by sync and reported as RETIRED by check; leftover skills are removed
by Boost on `boost:update`. The check now also honours
`boost.skills.exclude` in an app: an app that excluded a `jiannius-*` skill used to be told it was
MISSING.

**Package CI re-renders, so it compares.** `package-ci.yml` runs `composer update` with scripts, and an
adopted package's `post-update-cmd` runs `boost:update`, so the files are re-rendered before
`playbook:check` looks at them and the check alone passes whatever was committed. The `check-playbook`
step therefore also fails when `git status` shows a difference in `boost.json`, `AGENTS.md`, `CLAUDE.md`
or `.claude/` afterwards. `composer.lock`, which `composer update` rewrites, is not in that list.
Boost writes the running PHP version into `AGENTS.md`, so a package that calls the workflow once per
PHP version sets `check-playbook-php` to the version it renders with, and the step runs on that call only.

**Playbook does not adopt package mode in its own repo.** Boost discovers dependencies and never the
root package, so its own guidelines are invisible to it, and a committed `.claude/rules/playbook/`
here would load the rules twice for a maintainer whose sessions already read them from this checkout. Its own CI
leaves `check-playbook` off.

**Tests never touch the shared skeleton.** Testbench's skeleton is shared per checkout, and a
command run from a foreign working path re-points its `vendor` symlink. The end-to-end test runs
`vendor/bin/testbench` in a private copy of the skeleton, and asserts that the shared one gained no
file and kept its `vendor` link.

## The enforcement ladder

Why the design is shaped this way. Every rule sits on a rung, and picking the rung matters more
than the wording.

| Rung | Mechanism | Strength | Portable? |
|---|---|---|---|
| 1 | Prose in the agent files | Advisory — usually followed | Yes |
| 2 | Linters — Pint, PHPStan, Rector | Mechanical, blocks CI | **Yes** |
| 3 | Claude Code hooks | Deterministic, fires every time | No |
| 4 | Permissions in `settings.json` | Hard deny | No |
| 5 | CI + branch protection | Blocks the merge | **Yes** |

Two consequences run through every decision in this document:

1. **The two strongest rungs are also the two most portable.** Push enforcement down to linters
   and CI and vendor independence comes free — a teammate on Cursor loses speed, not correctness,
   because CI still blocks the bad release.
2. **A rule written as prose when it could be mechanical is a weaker rule.** "Use four spaces"
   belongs in Pint, not in a guideline. Reserve prose for what a linter cannot check: the *why*.

Worked example. "Production is off-limits" as a sentence is rung 1. As a permission it is rung 4,
but binds Claude Code only. As a CI check it is rung 5 — the only version that holds for someone
using a different editor.

## Packaging

- `jiannius/playbook` requires `laravel/boost`. Both are `require-dev` — they guide development,
  not runtime.
- The skeletons require only `jiannius/playbook`; Boost arrives transitively.
- Playbook therefore pins Boost's version for the whole fleet. That is the point: one place decides
  which Boost everyone is on. The cost is that a breaking Boost release blocks on a playbook update.
- `boost:update` now runs `playbook:sync` itself, so `post-update-cmd` needs no extra line.

## Settled

- **Org rules — rendered *and* settings-only.** Same source text, two channels: Boost renders it
  into every agent file, and it is mirrored into claude.ai Organization instructions for teammates
  with no repo. The audiences do not overlap. Accepted cost: the mirror is a manual paste with no
  staleness check. *(2026-08-28)*
- **Custom content lives outside any managed block, always.** *(2026-08-28)*
- **No vendor-specific work — with two deliberate exceptions, the task agents.** `AGENTS.md` is the
  general target, and Boost writes it for every agent it supports. The task agents and their
  routing rule are Claude Code only (`.claude/agents/playbook/`, `.claude/rules/playbook/`): what
  makes them worth shipping is a pinned model and effort per agent, and those are Claude settings
  with no cross-vendor equivalent. `jiannius-ui-review` is the second: it ships through Boost like
  every skill, but works only in Claude Code, because it needs Artifacts, artifact comments and the
  Agent tool. Its first lines send every other tool to a normal QA report. *(2026-10-20)*
  *(2026-08-28; agents exception 2026-10-16)*
- **Test enforcement is ours, not Boost's install-time answer.** Boost asks whether to enforce
  tests during `boost:install` and writes the resulting block into the agent files, but
  `boost.json` does not persist the answer. So every `composer update` runs `boost:update`, which
  recomposes with the answer defaulted off and **silently deletes the block** — no error, no
  failure, the rule simply stops being there. Observed on the app skeleton against
  `laravel/boost` 2.7.0.

  A rule that evaporates on an unrelated command is the exact decay this package exists to stop,
  and the fix is the one the enforcement ladder already prescribes: own the text. It now ships in
  `resources/boost/guidelines/core.blade.php`, which makes it version-controlled, reviewable, and
  enforced by `playbook:check` like everything else here. `tests/Feature/GuidelinesTest.php`
  fails if it goes missing again. *(2026-08-30)*

## Still to confirm


- Nothing outstanding. Skills ship at `resources/boost/skills/`.

## Reference

This document is the source of truth for delivery and enforcement. The team-facing overview —
what the four repos are for, and what to do day to day — is *How We Stay Aligned*:
https://claude.ai/code/artifact/91e6d9af-58a9-4af6-a84b-9f574a5fc861
