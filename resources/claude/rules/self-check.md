# Every pull request carries a self-check

After you open a pull request, or push to one, and before you tell anyone it is ready or ask for review:

1. Run `pr-reviewer` on it, and fix any "request changes".
   Its report ends `Run gate: clear at <sha>` or `Run gate: hold at <sha> — <files>`. Until `clear` for the PR's current head (a push moves it), do not install, build, migrate or serve the PR, here or through `qa-tester`. On `hold`, show the person the files and wait for their own yes (the coordinator's does not count), then tell `qa-tester` "the person approved running <files> at <sha>".
2. If it touches the UI (views, Livewire, CSS or JS), run `qa-tester`, and fix what it reports.
3. Check the build. GitHub Actions run only for release PRs, so where the PR goes decides how.
   - **Into the integration branch (`dev`):** no CI runs. Run what CI would run, locally on a clean checkout of the PR's final head: the full suite, `vendor/bin/pint --test`, `migrate:fresh --seed`, `php artisan playbook:check` and `composer audit --locked`, plus `npm run build` if the repo builds assets. A push after the run means running it again on the new head. If a check did run on the PR, it must be green too.
   - **A risky PR into `dev` also gets one GitHub run, started by hand on its final head.** Risky means it changes `composer.lock`, `package-lock.json`, a migration, `config/`, a workflow under `.github/`, or the PHP or Node version. Run `gh workflow run tests.yml --ref <branch>`, then `gh run watch <run-id> --exit-status` (`gh run list --workflow tests.yml --branch <branch> --event workflow_dispatch` gives the id). It catches what the Mac can't: Linux's case-sensitive file names, and the CI's PHP and MySQL versions.
   - **Into `main`** (and any PR in a repo without `dev`): wait for CI to go green: `gh pr checks <n> --watch`. If it is red, fix it, push and wait again.

   If every job of a run failed in about two seconds with no steps run, and the run's annotation names the billing state (`gh run view <run-id>` shows both), the repo is out of GitHub Actions credit, which is not a red build. Run what CI would have run, locally on a clean checkout of the PR head: the full suite, `vendor/bin/pint --test`, `migrate:fresh --seed`, `php artisan playbook:check` and `composer audit --locked`, plus `npm run build` if the repo builds assets. Don't wait for the monthly credit to reset. A push after the local run means running it again on the new head. If the credit is back before a PR into `main` merges, re-run CI on the current head and wait for green.
4. Add a `## Self-check` section to the PR **description**, not a comment: the reviewer's verdict and requirement check, the QA result or "n/a — no UI", the build result, and whether you checked it by hand. The build result is "CI green"; or "CI: none for PRs into dev — full suite green locally at `<sha>`, N tests", plus "CI (by hand, risky PR) green at `<sha>`" for a risky one; or "CI out of credit — full suite green locally at `<sha>`, N tests".

A PR without that section is not ready. Skip the self-check only for a docs-only or config-only PR, or for the release PR (the integration branch into `main`). The docs-only or config-only skip never covers a PR into `dev` that changes a file on the risky list in step 3: that PR gets the self-check, its by-hand GitHub run included. The full steps are in `jiannius-dev`, step 8.

If you are a task agent (`pr-fixer`, `plan-executor` and so on), do not run the self-check yourself: report back, and the main session runs it.
