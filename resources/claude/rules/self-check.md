# Every pull request carries a self-check

After you open a pull request, or push to one, and before you tell anyone it is ready or ask for review:

1. Run `pr-reviewer` on it, and fix any "request changes".
2. If it touches the UI (views, Livewire, CSS or JS), run `qa-tester`, and fix what it reports.
3. Wait for CI to go green: `gh pr checks <n> --watch`. If it is red, fix it, push and wait again.
   If the checks died in about two seconds with no steps run, the repo is out of GitHub Actions credit, which is not a red build. Run the full suite, `migrate:fresh --seed` and `php artisan playbook:check` locally on a clean checkout of the PR head, and don't wait for the credit to reset. If the PR is still open once it resets, re-run CI before it merges.
4. Add a `## Self-check` section to the PR **description**, not a comment: the reviewer's verdict and requirement check, the QA result or "n/a — no UI", "CI green" (or "CI out of credit — full suite green locally at `<sha>`, N tests"), and whether you checked it by hand.

A PR without that section is not ready. Skip the self-check only for a docs-only or config-only PR, or for the release PR (the integration branch into `main`). The full steps are in `jiannius-dev`, step 8.

If you are a task agent (`pr-fixer`, `plan-executor` and so on), do not run the self-check yourself: report back, and the main session runs it.
