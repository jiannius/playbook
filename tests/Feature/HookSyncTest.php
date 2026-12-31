<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Jiannius\Playbook\Agents\HookSettings;
use Jiannius\Playbook\Support\Repo;

/**
 * playbook:sync installs the push block: the script into .claude/hooks/playbook/, and one
 * PreToolUse entry into .claude/settings.json. That file is the project's own, so these assert
 * its exact text: nothing but that entry may change.
 */

/**
 * The expected settings text, with CMD standing for the hook's command as JSON writes it.
 */
function hookText(string $text): string
{
    return str_replace('CMD', (string) json_encode(HookSettings::COMMAND, JSON_UNESCAPED_SLASHES), $text);
}

/** A project holding $settings (null writes none), synced once. Returns the project directory. */
function syncedProject(?string $settings): string
{
    $dir = test()->fakeProject(boostJson(), installAgents: false);

    if ($settings !== null) {
        is_dir($dir.'/.claude') || mkdir($dir.'/.claude', 0755, true);
        file_put_contents($dir.'/.claude/settings.json', hookText($settings));
    }

    test()->artisan('playbook:sync')->assertExitCode(0);

    return $dir;
}

function settingsOf(string $dir): string
{
    return (string) file_get_contents($dir.'/.claude/settings.json');
}

$fresh = <<<'JSON'
{
    "hooks": {
        "PreToolUse": [
            {
                "matcher": "Bash",
                "hooks": [
                    {
                        "type": "command",
                        "command": CMD
                    }
                ]
            }
        ]
    }
}

JSON;

it('pins the command the settings entry runs', function () {
    expect(HookSettings::COMMAND)->toBe(
        'f="$CLAUDE_PROJECT_DIR/.claude/hooks/playbook/block-push.sh"; if [ -f "$f" ]; then bash "$f" || echo \'{"systemMessage":"playbook: the push block could not run."}\'; fi'
    );
});

it('writes the script byte for byte and creates settings.json', function () use ($fresh) {
    $dir = syncedProject(null);
    $script = $dir.'/.claude/hooks/playbook/block-push.sh';

    expect(is_link($script))->toBeFalse()
        ->and(file_get_contents($script))->toBe(file_get_contents(dirname(__DIR__, 2).'/resources/claude/hooks/block-push.sh'))
        ->and(settingsOf($dir))->toBe(hookText($fresh));
});

it('adds its group and leaves the rest of the file byte for byte', function () {
    $mine = <<<'JSON'
{
  "permissions": {
    "allow": ["Bash(git status)"],
    "deny": [
      "Bash(git push origin main:*)"
    ]
  },
  "env": {"A": "b/c \u00e9", "EMPTY": {}},
  "hooks": {
    "SessionStart": [],
    "PreToolUse": [
      {
        "matcher": "Bash",
        "hooks": [
          { "type": "command", "command": "./mine.sh" }
        ]
      }
    ],
    "PostToolUse": [ {"matcher": "Edit", "hooks": []} ]
  },
  "model": "opus"
}

JSON;

    $expected = <<<'JSON'
{
  "permissions": {
    "allow": ["Bash(git status)"],
    "deny": [
      "Bash(git push origin main:*)"
    ]
  },
  "env": {"A": "b/c \u00e9", "EMPTY": {}},
  "hooks": {
    "SessionStart": [],
    "PreToolUse": [
      {
        "matcher": "Bash",
        "hooks": [
          { "type": "command", "command": "./mine.sh" }
        ]
      },
      {
        "matcher": "Bash",
        "hooks": [
          {
            "type": "command",
            "command": CMD
          }
        ]
      }
    ],
    "PostToolUse": [ {"matcher": "Edit", "hooks": []} ]
  },
  "model": "opus"
}

JSON;

    $dir = syncedProject($mine);

    expect(settingsOf($dir))->toBe(hookText($expected));

    $this->artisan('playbook:sync')->assertExitCode(0)->expectsOutputToContain('settings.json current');

    expect(settingsOf($dir))->toBe(hookText($expected));
});

it('lays the entry out like the file', function (string $before, string $after) {
    $dir = syncedProject($before);

    expect(settingsOf($dir))->toBe(hookText($after));

    $this->artisan('playbook:sync')->assertExitCode(0);

    expect(settingsOf($dir))->toBe(hookText($after));
})->with([
    'two spaces, no hooks' => [
        "{\n  \"model\": \"opus\"\n}\n",
        "{\n  \"model\": \"opus\",\n  \"hooks\": {\n    \"PreToolUse\": [\n      {\n        \"matcher\": \"Bash\",\n        \"hooks\": [\n          {\n            \"type\": \"command\",\n            \"command\": CMD\n          }\n        ]\n      }\n    ]\n  }\n}\n",
    ],
    'four spaces, other hooks only' => [
        "{\n    \"hooks\": {\n        \"Stop\": []\n    }\n}\n",
        "{\n    \"hooks\": {\n        \"Stop\": [],\n        \"PreToolUse\": [\n            {\n                \"matcher\": \"Bash\",\n                \"hooks\": [\n                    {\n                        \"type\": \"command\",\n                        \"command\": CMD\n                    }\n                ]\n            }\n        ]\n    }\n}\n",
    ],
    'tabs' => [
        "{\n\t\"model\": \"opus\"\n}\n",
        "{\n\t\"model\": \"opus\",\n\t\"hooks\": {\n\t\t\"PreToolUse\": [\n\t\t\t{\n\t\t\t\t\"matcher\": \"Bash\",\n\t\t\t\t\"hooks\": [\n\t\t\t\t\t{\n\t\t\t\t\t\t\"type\": \"command\",\n\t\t\t\t\t\t\"command\": CMD\n\t\t\t\t\t}\n\t\t\t\t]\n\t\t\t}\n\t\t]\n\t}\n}\n",
    ],
    'CRLF, no trailing newline' => [
        "{\r\n  \"model\": \"opus\"\r\n}",
        "{\r\n  \"model\": \"opus\",\r\n  \"hooks\": {\r\n    \"PreToolUse\": [\r\n      {\r\n        \"matcher\": \"Bash\",\r\n        \"hooks\": [\r\n          {\r\n            \"type\": \"command\",\r\n            \"command\": CMD\r\n          }\r\n        ]\r\n      }\r\n    ]\r\n  }\r\n}",
    ],
    'one line' => [
        '{"permissions":{"deny":[]}}',
        '{"permissions":{"deny":[]},"hooks":{"PreToolUse":[{"matcher":"Bash","hooks":[{"type":"command","command":CMD}]}]}}',
    ],
    'one line with a group of its own' => [
        "{\"hooks\":{\"PreToolUse\":[{\"matcher\":\"Read\",\"hooks\":[]}]}}\n",
        "{\"hooks\":{\"PreToolUse\":[{\"matcher\":\"Read\",\"hooks\":[]},{\"matcher\":\"Bash\",\"hooks\":[{\"type\":\"command\",\"command\":CMD}]}]}}\n",
    ],
    'an empty object, no trailing newline' => [
        '{}',
        "{\n    \"hooks\": {\n        \"PreToolUse\": [\n            {\n                \"matcher\": \"Bash\",\n                \"hooks\": [\n                    {\n                        \"type\": \"command\",\n                        \"command\": CMD\n                    }\n                ]\n            }\n        ]\n    }\n}",
    ],
    'an empty hooks object' => [
        "{\n  \"hooks\": {}\n}\n",
        "{\n  \"hooks\": {\n    \"PreToolUse\": [\n      {\n        \"matcher\": \"Bash\",\n        \"hooks\": [\n          {\n            \"type\": \"command\",\n            \"command\": CMD\n          }\n        ]\n      }\n    ]\n  }\n}\n",
    ],
    'an empty list' => [
        "{\n  \"hooks\": {\n    \"PreToolUse\": []\n  }\n}\n",
        "{\n  \"hooks\": {\n    \"PreToolUse\": [\n      {\n        \"matcher\": \"Bash\",\n        \"hooks\": [\n          {\n            \"type\": \"command\",\n            \"command\": CMD\n          }\n        ]\n      }\n    ]\n  }\n}\n",
    ],
]);

it('leaves a file that already has the hook alone, however it is written', function (string $settings) {
    expect(settingsOf(syncedProject($settings)))->toBe(hookText($settings));
})->with([
    'beside a project hook in one group' => ['{"hooks":{"PreToolUse":[{"matcher":"Bash","hooks":[{"type":"command","command":"./mine.sh"},{"command":CMD,"type":"command"}]}]}}'],
    'first of the groups' => ["{\n \"hooks\": {\"PreToolUse\": [\n {\"matcher\": \"Bash\", \"hooks\": [{\"type\": \"command\", \"command\": CMD}]},\n {\"matcher\": \"Edit\", \"hooks\": []}\n ]}\n}\n"],
]);

it('replaces an altered copy and keeps everything else', function (string $before, string $after) {
    $dir = syncedProject($before);

    expect(settingsOf($dir))->toBe(hookText($after));

    $this->artisan('playbook:sync')->assertExitCode(0);

    expect(settingsOf($dir))->toBe(hookText($after));
})->with(function () {
    $ours = '{"matcher":"Bash","hooks":[{"type":"command","command":CMD}]}';
    $old = '{"type":"command","command":"bash .claude/hooks/playbook/block-push.sh"}';
    $mine = '{"type":"command","command":"./mine.sh"}';
    $list = fn (string ...$groups): string => '{"hooks":{"PreToolUse":['.implode(',', $groups).']},"model":"opus"}';

    return [
        'an edited command, alone in its group' => [$list('{"matcher":"Bash","hooks":['.$old.']}'), $list($ours)],
        'an edited command beside a project hook' => [
            $list('{"matcher":"Bash","hooks":['.$old.','.$mine.']}'),
            $list('{"matcher":"Bash","hooks":['.$mine.']}', $ours),
        ],
        'last in its group' => [
            $list('{"matcher":"Bash","hooks":['.$mine.','.$old.']}'),
            $list('{"matcher":"Bash","hooks":['.$mine.']}', $ours),
        ],
        'an added key' => [
            $list('{"matcher":"Bash","hooks":[{"type":"command","command":CMD,"timeout":1}]}'),
            $list($ours),
        ],
        'another matcher' => [$list('{"matcher":"Write","hooks":[{"type":"command","command":CMD}]}'), $list($ours)],
        'twice' => [$list($ours, $ours), $list($ours)],
        'between project groups' => [
            $list('{"matcher":"A","hooks":[]}', '{"matcher":"Bash","hooks":['.$old.']}', '{"matcher":"B","hooks":['.$mine.']}'),
            $list('{"matcher":"A","hooks":[]}', '{"matcher":"B","hooks":['.$mine.']}', $ours),
        ],
    ];
});

it('replaces an altered copy in a pretty file', function () use ($fresh) {
    $dir = syncedProject(str_replace('CMD', '"bash .claude/hooks/playbook/block-push.sh"', $fresh));

    expect(settingsOf($dir))->toBe(hookText($fresh));
});

it('reports a settings file it cannot edit, and never writes it', function (string $settings, string $reason) {
    $dir = $this->fakeProject(boostJson(), installAgents: false);
    is_dir($dir.'/.claude') || mkdir($dir.'/.claude', 0755, true);
    file_put_contents($dir.'/.claude/settings.json', $settings);

    $this->artisan('playbook:sync')
        ->assertExitCode(0)
        ->expectsOutputToContain('.claude/settings.json: '.$reason);

    expect(settingsOf($dir))->toBe($settings)
        ->and($dir.'/.claude/hooks/playbook/block-push.sh')->toBeFile();
})->with([
    'invalid JSON' => ["{\n  \"model\": \"opus\",\n}\n", 'is not valid JSON'],
    'empty' => ['', 'is not valid JSON'],
    'a list' => ['[]', 'is not a JSON object'],
    'hooks as a list' => ['{"hooks":[]}', 'has a "hooks" that is not an object'],
    'hooks as null' => ['{"hooks":null}', 'has a "hooks" that is not an object'],
    'PreToolUse as an object' => ['{"hooks":{"PreToolUse":{}}}', 'has a "hooks.PreToolUse" that is not a list'],
]);

it('leaves a symlinked settings.json and its target alone', function () {
    $dir = $this->fakeProject(boostJson(), installAgents: false);
    is_dir($dir.'/.claude') || mkdir($dir.'/.claude', 0755, true);
    file_put_contents($dir.'/elsewhere.json', '{}');
    symlink($dir.'/elsewhere.json', $dir.'/.claude/settings.json');

    expect(Artisan::call('playbook:sync'))->toBe(0)
        ->and(Artisan::output())
        ->toContain('is a symlink')
        ->toContain('playbook cannot manage the push block in this file')
        ->and(is_link($dir.'/.claude/settings.json'))->toBeTrue()
        ->and(file_get_contents($dir.'/elsewhere.json'))->toBe('{}');
});

it('has no opt-out: disabled and excluded agents still get the push block', function () use ($fresh) {
    config(['playbook.agents.enabled' => false, 'playbook.agents.except' => ['block-push']]);

    $dir = syncedProject(null);

    expect($dir.'/.claude/hooks/playbook/block-push.sh')->toBeFile()
        ->and(settingsOf($dir))->toBe(hookText($fresh));
});

it('installs nothing when Claude Code is not enabled', function () {
    $dir = $this->fakeProject(boostJson(['agents' => ['codex']]), installAgents: false);

    $this->artisan('playbook:sync')->assertExitCode(0);

    expect($dir.'/.claude/hooks')->not->toBeDirectory()
        ->and($dir.'/.claude/settings.json')->not->toBeFile();
});

it('rewrites an edited script and removes a file it no longer ships', function () {
    $dir = syncedProject(null);
    $hooks = $dir.'/.claude/hooks/playbook';

    file_put_contents($hooks.'/block-push.sh', "exit 0\n");
    file_put_contents($hooks.'/old.sh', "exit 0\n");
    file_put_contents($dir.'/.claude/hooks/mine.sh', "exit 0\n");

    $this->artisan('playbook:sync')->assertExitCode(0);

    expect(file_get_contents($hooks.'/block-push.sh'))->toContain('Managed by jiannius/playbook')
        ->and($hooks.'/old.sh')->not->toBeFile()
        ->and($dir.'/.claude/hooks/mine.sh')->toBeFile();
});

it('leaves a symlinked hooks directory and its target alone', function () {
    $dir = $this->fakeProject(boostJson(), installAgents: false);
    mkdir($dir.'/elsewhere', 0755, true);
    mkdir($dir.'/.claude/hooks', 0755, true);
    symlink($dir.'/elsewhere', $dir.'/.claude/hooks/playbook');

    $this->artisan('playbook:sync')->assertExitCode(0)->expectsOutputToContain('is a symlink, left alone');

    expect(glob($dir.'/elsewhere/*'))->toBe([]);
});

it('installs into the package root in package mode', function () use ($fresh) {
    $skeleton = $this->fakeProject(boostJson(), installSkills: false, installAgents: false);
    $root = $this->fakePackageRoot();

    $this->artisan('playbook:sync')->assertExitCode(0);

    expect($root.'/.claude/hooks/playbook/block-push.sh')->toBeFile()
        ->and(settingsOf($root))->toBe(hookText($fresh))
        ->and($skeleton.'/.claude')->not->toBeDirectory();
})->skip(fn () => ! Repo::boostSupportsPackages(), 'package mode needs Boost 2.11');
