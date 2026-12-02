<?php

declare(strict_types=1);

use Jiannius\Playbook\Agents\AgentCatalog;
use Jiannius\Playbook\Console\CheckCommand;
use Jiannius\Playbook\PlaybookServiceProvider;
use Jiannius\Playbook\Support\Repo;
use Laravel\Boost\Support\TestbenchProjectManager;
use Laravel\Roster\ProjectManager;

/**
 * Package mode: playbook inside a Testbench package, where base_path() is a throwaway skeleton
 * under vendor/ and the repo is the Testbench working path.
 *
 * `Repo::fakePackage()` stands in for `vendor/bin/testbench` (the only thing that defines
 * TESTBENCH_CORE). The real chain is in PackageModeEndToEndTest.
 */
describe('an app that has Testbench installed', function () {
    it('is not a package: Testbench being installed is not Testbench being the CLI', function () {
        // The risk is real: the helper a naive check would key on exists here.
        expect(function_exists('Orchestra\Testbench\package_path'))->toBeTrue();

        expect(Repo::isPackage())->toBeFalse()
            ->and(Repo::path())->toBe(base_path())
            ->and(Repo::path('.claude'))->toBe(base_path('.claude'));
    });

    it('renders all eleven agents and excludes no jiannius skill', function () {
        expect(AgentCatalog::rendered())->toHaveCount(11)
            ->and(AgentCatalog::except())->toBe([])
            ->and(config('boost.skills.exclude'))->toBe([])
            ->and(Repo::excludedSkills())->toBe([]);
    });

    it('does not take over the project manager', function () {
        $manager = app(ProjectManager::class);

        expect($manager instanceof TestbenchProjectManager)->toBeFalse();
    });

    it('writes fix lines for artisan', function () {
        $this->fakeProject(boostJson: null);

        $this->artisan('playbook:check')
            ->assertExitCode(CheckCommand::BROKEN)
            ->expectsOutputToContain('php artisan boost:install');
    });
});

describe('routing', function () {
    it('writes into the package root and nothing into the skeleton', function () {
        $skeleton = $this->fakeProject(boostJson(['skills' => ['jiannius-dev']]), installSkills: false, installAgents: false);
        $root = $this->fakePackageRoot();

        expect(base_path())->toBe($skeleton)
            ->and(Repo::path())->toBe($root);

        $this->artisan('playbook:sync')->assertExitCode(0);

        expect(glob($root.'/.claude/agents/playbook/*.md'))->toHaveCount(7)
            ->and(glob($root.'/.claude/rules/playbook/*.md'))->toHaveCount(3)
            ->and(is_dir($skeleton.'/.claude'))->toBeFalse();
    })->skip(fn () => ! Repo::boostSupportsPackages(), 'package mode needs Boost 2.11');

    it('checks the package root, not the skeleton', function () {
        // The skeleton holds a complete, current install. The package root holds nothing. A check
        // that read the skeleton would pass.
        $skeleton = $this->fakeProject(boostJson(['skills' => ['jiannius-dev']]));
        agentsGuidelinesCurrent($skeleton, $this->renderedGuidelines());
        $this->fakePackageRoot();

        $this->artisan('playbook:check')
            ->assertExitCode(CheckCommand::STALE)
            ->expectsOutputToContain('is not installed');
    })->skip(fn () => ! Repo::boostSupportsPackages(), 'package mode needs Boost 2.11');
});

describe('what a package skips', function () {
    it('renders the seven repo-generic agents', function () {
        $this->fakeProject(boostJson());
        $this->fakePackageRoot();

        expect(array_keys(AgentCatalog::rendered()))->toBe([
            'architect', 'auditor', 'debugger', 'dependency-updater', 'plan-executor', 'pr-fixer', 'pr-reviewer',
        ]);
    });

    it('skips the app-only agents and skills, and keeps what a repo opted out of', function () {
        config(['playbook.agents.except' => ['architect'], 'boost.skills.exclude' => ['jiannius-wrap-up']]);
        $this->fakeProject(boostJson());
        $this->fakePackageRoot();

        expect(AgentCatalog::except())->toBe(['architect', ...Repo::APP_ONLY_AGENTS])
            ->and(Repo::excludedSkills())->toBe(['jiannius-wrap-up', ...Repo::APP_ONLY_SKILLS]);
    });

    it('names only agents and skills the package ships', function () {
        $skills = array_map('basename', glob(dirname(__DIR__, 2).'/resources/boost/skills/*', GLOB_ONLYDIR));

        expect(array_diff(Repo::APP_ONLY_AGENTS, array_keys(AgentCatalog::shipped())))->toBe([])
            ->and(array_diff(Repo::APP_ONLY_SKILLS, $skills))->toBe([]);
    });

    it('removes a skipped agent left behind by an earlier install', function () {
        $dir = $this->fakeProject(boostJson(['skills' => ['jiannius-dev']]));
        $this->fakePackageRoot($dir);

        expect(is_file($dir.'/.claude/agents/playbook/qa-tester.md'))->toBeTrue();

        $this->artisan('playbook:sync')->assertExitCode(0);

        expect(glob($dir.'/.claude/agents/playbook/*.md'))->toHaveCount(7)
            ->and(is_file($dir.'/.claude/agents/playbook/qa-tester.md'))->toBeFalse();
    })->skip(fn () => ! Repo::boostSupportsPackages(), 'package mode needs Boost 2.11');

    it('reports RETIRED for a skipped agent that is still installed', function () {
        $dir = $this->fakeProject(boostJson(['skills' => ['jiannius-dev', 'jiannius-wrap-up']]));
        agentsGuidelinesCurrent($dir, $this->renderedGuidelines());
        $this->fakePackageRoot($dir);
        exec('rm -rf '.escapeshellarg($dir.'/.claude/skills/jiannius-qa-tester').' '.escapeshellarg($dir.'/.claude/skills/jiannius-ui-review').' '.escapeshellarg($dir.'/.claude/skills/jiannius-use-cases'));

        $this->artisan('playbook:check')
            ->assertExitCode(CheckCommand::STALE)
            ->expectsOutputToContain('RETIRED');
    })->skip(fn () => ! Repo::boostSupportsPackages(), 'package mode needs Boost 2.11');

    it('passes the check with only the package content installed', function () {
        $dir = $this->fakePackageProject();
        agentsGuidelinesCurrent($dir, $this->renderedGuidelines());

        $this->artisan('playbook:check')->assertExitCode(CheckCommand::OK);
    })->skip(fn () => ! Repo::boostSupportsPackages(), 'package mode needs Boost 2.11');

    it('tells a package to rename or delete a clashing agent, not to opt out in a config it has no way to have', function () {
        $dir = $this->fakePackageProject();
        agentsGuidelinesCurrent($dir, $this->renderedGuidelines());
        projectAgent($dir, 'mine.md', 'debugger');

        // No trailing full stop: the check's bullet list wraps at 80 columns.
        $this->artisan('playbook:check')
            ->assertExitCode(CheckCommand::BROKEN)
            ->expectsOutputToContain('Rename or delete yours')
            ->doesntExpectOutputToContain('config/playbook.php');

        $this->artisan('playbook:sync')
            ->assertExitCode(0)
            ->expectsOutputToContain('Rename or delete yours')
            ->doesntExpectOutputToContain('config/playbook.php');
    })->skip(fn () => ! Repo::boostSupportsPackages(), 'package mode needs Boost 2.11');

    it('still demands the repo-generic skills', function () {
        $dir = $this->fakePackageProject();
        agentsGuidelinesCurrent($dir, $this->renderedGuidelines());
        exec('rm -rf '.escapeshellarg($dir.'/.claude/skills/jiannius-wrap-up'));

        $this->artisan('playbook:check')
            ->assertExitCode(CheckCommand::STALE)
            ->expectsOutputToContain('jiannius-wrap-up');
    })->skip(fn () => ! Repo::boostSupportsPackages(), 'package mode needs Boost 2.11');
});

describe('the provider', function () {
    it('swaps a plain project manager for the Testbench one, and leaves it alone once Boost does', function () {
        $provider = new PlaybookServiceProvider(app());
        $register = new ReflectionMethod($provider, 'registerPackageMode');

        // What Roster does after Boost: rebinds the plain manager.
        app()->singleton(ProjectManager::class, fn () => new ProjectManager);
        $register->invoke($provider);

        expect(app(ProjectManager::class))->toBeInstanceOf(TestbenchProjectManager::class);

        // Boost fixed: it is already the Testbench one, and stays the same instance.
        app()->forgetInstance(ProjectManager::class);
        app()->singleton(ProjectManager::class, fn () => new TestbenchProjectManager);
        $register->invoke($provider);

        expect(app(ProjectManager::class))->toBeInstanceOf(TestbenchProjectManager::class);
    })->skip(fn () => ! Repo::boostSupportsPackages(), 'package mode needs Boost 2.11');

    it('puts the app-only skills in boost.skills.exclude', function () {
        config(['boost.skills.exclude' => ['jiannius-wrap-up']]);
        $this->fakePackageRoot();

        $provider = new PlaybookServiceProvider(app());
        (new ReflectionMethod($provider, 'registerPackageMode'))->invoke($provider);

        expect(config('boost.skills.exclude'))->toBe(['jiannius-wrap-up', ...Repo::APP_ONLY_SKILLS]);
    });
});

describe('guards', function () {
    it('refuses on a Boost that writes into the skeleton', function () {
        $this->fakeProject(boostJson());
        $this->fakePackageRoot();

        $this->artisan('playbook:check')
            ->assertExitCode(CheckCommand::BROKEN)
            ->expectsOutputToContain('laravel/boost 2.11 or later');
    })->skip(fn () => Repo::boostSupportsPackages(), 'Boost supports packages here');

    it('refuses to sync on a Boost that writes into the skeleton, and writes nothing', function () {
        $dir = $this->fakeProject(boostJson(), installSkills: false, installAgents: false);
        $this->fakePackageRoot($dir);

        $this->artisan('playbook:sync')
            ->assertExitCode(2)
            ->expectsOutputToContain('laravel/boost 2.11 or later');

        expect(is_dir($dir.'/.claude'))->toBeFalse();
    })->skip(fn () => Repo::boostSupportsPackages(), 'Boost supports packages here');

    it('refuses to run from outside the package root', function () {
        $dir = $this->fakeProject(boostJson());
        $this->fakePackageRoot($dir);
        chdir(sys_get_temp_dir());

        $this->artisan('playbook:check')
            ->assertExitCode(CheckCommand::BROKEN)
            ->expectsOutputToContain('Run this from the package root');
    })->skip(fn () => ! Repo::boostSupportsPackages(), 'package mode needs Boost 2.11');

    it('refuses to sync from outside the package root, and writes nothing', function () {
        $dir = $this->fakeProject(boostJson(), installSkills: false, installAgents: false);
        $this->fakePackageRoot($dir);
        chdir(sys_get_temp_dir());

        $this->artisan('playbook:sync')
            ->assertExitCode(2)
            ->expectsOutputToContain('Run this from the package root');

        expect(is_dir($dir.'/.claude'))->toBeFalse();
    })->skip(fn () => ! Repo::boostSupportsPackages(), 'package mode needs Boost 2.11');
});

describe('wording', function () {
    it('points a package at vendor/bin/testbench', function () {
        $this->fakeProject(boostJson: null);
        $this->fakePackageRoot(base_path());

        $this->artisan('playbook:check')
            ->assertExitCode(CheckCommand::BROKEN)
            ->expectsOutputToContain('vendor/bin/testbench boost:install');
    })->skip(fn () => ! Repo::boostSupportsPackages(), 'package mode needs Boost 2.11');

    it('builds the command for the mode it is in', function () {
        expect(Repo::command('boost:update'))->toBe('php artisan boost:update');

        $this->fakePackageRoot();

        expect(Repo::command('boost:update'))->toBe('vendor/bin/testbench boost:update');
    });
});

describe('an app that lists a skill in boost.skills.exclude', function () {
    it('is not told the skill is missing', function () {
        $dir = $this->fakeProject(boostJson());
        agentsGuidelinesCurrent($dir, $this->renderedGuidelines());
        exec('rm -rf '.escapeshellarg($dir.'/.claude/skills/jiannius-qa-tester'));

        $this->artisan('playbook:check')->assertExitCode(CheckCommand::STALE);

        config(['boost.skills.exclude' => ['jiannius-qa-tester']]);

        $this->artisan('playbook:check')->assertExitCode(CheckCommand::OK);
    });
});
