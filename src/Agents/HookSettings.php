<?php

declare(strict_types=1);

namespace Jiannius\Playbook\Agents;

use Jiannius\Playbook\Support\Repo;
use RuntimeException;
use stdClass;

/**
 * The one entry playbook owns in .claude/settings.json: the PreToolUse hook that blocks a push to
 * main or dev.
 *
 * The file is the project's own, so it is spliced as text and never re-encoded: everything but
 * that entry stays byte for byte. The writer (AgentSync) and the gate (playbook:check) both read
 * this class.
 */
final class HookSettings
{
    public const PATH = '.claude/settings.json';

    public const SCRIPT = AgentCatalog::HOOKS_DIR.'/block-push.sh';

    /**
     * Does nothing when the script is not there, and never exits non-zero: a bash syntax error
     * exits 2, which would block every Bash command.
     */
    public const COMMAND = 'f="$CLAUDE_PROJECT_DIR/'.self::SCRIPT.'"; if [ -f "$f" ]; then bash "$f" || echo \'{"systemMessage":"playbook: the push block could not run."}\'; fi';

    private const HOOK = ['type' => 'command', 'command' => self::COMMAND];

    private const GROUP = ['matcher' => 'Bash', 'hooks' => [self::HOOK]];

    /**
     * @return string ManagedDirectory::WRITTEN, UPDATED or CURRENT
     *
     * @throws RuntimeException why the file is left alone
     */
    public function sync(): string
    {
        $path = Repo::path(self::PATH);
        $existed = is_file($path);
        $wanted = $this->wanted();

        if ($wanted === null) {
            return ManagedDirectory::CURRENT;
        }

        is_dir(dirname($path)) || mkdir(dirname($path), 0755, true);
        file_put_contents($path, $wanted);

        return $existed ? ManagedDirectory::UPDATED : ManagedDirectory::WRITTEN;
    }

    /**
     * The text settings.json should hold, or null when it already has the hook. Writes nothing.
     *
     * @throws RuntimeException why playbook will not write the file
     */
    public function wanted(): ?string
    {
        $path = Repo::path(self::PATH);

        if (is_link($path)) {
            throw new RuntimeException('is a symlink');
        }

        if (file_exists($path) && ! is_file($path)) {
            throw new RuntimeException('is not a file');
        }

        $json = is_file($path) ? (string) file_get_contents($path) : "{}\n";
        $settings = json_decode($json);

        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new RuntimeException('is not valid JSON ('.json_last_error_msg().')');
        }

        if (! $settings instanceof stdClass) {
            throw new RuntimeException('is not a JSON object');
        }

        if (property_exists($settings, 'hooks') && ! $settings->hooks instanceof stdClass) {
            throw new RuntimeException('has a "hooks" that is not an object');
        }

        if (isset($settings->hooks) && property_exists($settings->hooks, 'PreToolUse') && ! is_array($settings->hooks->PreToolUse)) {
            throw new RuntimeException('has a "hooks.PreToolUse" that is not a list');
        }

        return $this->installed($settings) ? null : $this->splice($json);
    }

    /** One hook in a "Bash" group is exactly ours, and no other hook runs the script. */
    private function installed(stdClass $settings): bool
    {
        $found = [];

        foreach ($settings->hooks->PreToolUse ?? [] as $group) {
            foreach ($this->hooksOf($group) as $hook) {
                if ($this->runsScript($hook)) {
                    $keys = (array) $hook;
                    ksort($keys);
                    $found[] = [$group->matcher ?? null, $keys];
                }
            }
        }

        // Both sides key-sorted: the order the two keys are written in does not matter.
        return $found === [['Bash', ['command' => self::COMMAND, 'type' => 'command']]];
    }

    /** @return array<int, mixed> */
    private function hooksOf(mixed $group): array
    {
        return $group instanceof stdClass && is_array($group->hooks ?? null) ? $group->hooks : [];
    }

    private function runsScript(mixed $hook): bool
    {
        return str_contains((string) json_encode($hook, JSON_UNESCAPED_SLASHES), self::SCRIPT);
    }

    /** Takes out the altered copies of the hook and appends ours as a group of its own. */
    private function splice(string $original): string
    {
        $json = $original;

        while (($without = $this->withoutOneCopy($json)) !== null) {
            $json = $without;
        }

        $root = $this->locate($json);
        $hooks = $root['items']['hooks'] ?? null;

        $json = match (true) {
            $hooks === null => $this->append($json, $root, ['PreToolUse' => [self::GROUP]], 'hooks'),
            ! isset($hooks['items']['PreToolUse']) => $this->append($json, $hooks, [self::GROUP], 'PreToolUse'),
            default => $this->append($json, $hooks['items']['PreToolUse'], self::GROUP),
        };

        // The safety net: the new text must decode to the old settings plus exactly this change.
        // Decoded as objects, so {} and [] stay distinct.
        if (serialize(json_decode($json)) !== serialize($this->changed(json_decode($original)))) {
            throw new RuntimeException('could not be edited safely; add the hook by hand');
        }

        return $json;
    }

    private function changed(stdClass $settings): stdClass
    {
        $settings->hooks ??= new stdClass;
        $groups = [];

        foreach ($settings->hooks->PreToolUse ?? [] as $group) {
            $hooks = $this->hooksOf($group);
            $kept = array_values(array_filter($hooks, fn (mixed $hook): bool => ! $this->runsScript($hook)));

            if (count($kept) !== count($hooks)) {
                if ($kept === []) {
                    continue;
                }

                $group->hooks = $kept;
            }

            $groups[] = $group;
        }

        $groups[] = json_decode((string) json_encode(self::GROUP));
        $settings->hooks->PreToolUse = $groups;

        return $settings;
    }

    /** The text without one altered copy, and without its group if that leaves it empty. Null when none is left. */
    private function withoutOneCopy(string $json): ?string
    {
        foreach (json_decode($json)->hooks->PreToolUse ?? [] as $index => $group) {
            $hooks = $this->hooksOf($group);
            $copies = array_keys(array_filter($hooks, $this->runsScript(...)));

            if ($copies === []) {
                continue;
            }

            $groups = $this->locate($json)['items']['hooks']['items']['PreToolUse'];

            return count($copies) === count($hooks)
                ? $this->remove($json, $groups, $index)
                : $this->remove($json, $groups['items'][$index]['items']['hooks'], $copies[0]);
        }

        return null;
    }

    /**
     * Where each value sits in a text that has already decoded cleanly. `items` are an object's
     * members by name or an array's elements, and `last` is the one written last.
     *
     * @return array{start: int, end: int, items: array<int|string, mixed>, last: ?array{start: int, end: int}}
     */
    private function locate(string $json, int &$at = 0): array
    {
        $space = " \t\r\n";
        $at += strspn($json, $space, $at);
        $node = ['start' => $at, 'end' => $at, 'items' => [], 'last' => null];
        $open = $json[$at];

        if ($open === '{' || $open === '[') {
            $at++;

            while (true) {
                $at += strspn($json, $space.',', $at);

                if ($json[$at] === '}' || $json[$at] === ']') {
                    break;
                }

                $start = $at;

                if ($open === '{') {
                    $key = $this->locate($json, $at);
                    $at += strspn($json, $space.':', $at);
                    $name = (string) json_decode(substr($json, $key['start'], $key['end'] - $key['start']));
                    $node['items'][$name] = $this->locate($json, $at);
                } else {
                    $node['items'][] = $this->locate($json, $at);
                }

                $node['last'] = ['start' => $start, 'end' => $at];
            }

            $at++;
        } elseif ($open === '"') {
            preg_match('/\G"(?:[^"\\\\]++|\\\\.)*+"/s', $json, $string, 0, $at);
            $at += strlen($string[0]);
        } else {
            $at += strcspn($json, $space.',]}', $at);
        }

        $node['end'] = $at;

        return $node;
    }

    /**
     * Adds a value at the end of an object (under $key) or of an array, laid out like the file.
     *
     * @param  array{start: int, end: int, last: ?array{start: int, end: int}}  $into
     * @param  array<int|string, mixed>  $value
     */
    private function append(string $json, array $into, array $value, ?string $key = null): string
    {
        ['start' => $open, 'end' => $close, 'last' => $last] = $into;

        $document = trim($json);

        // A file written on one line, or a list kept on one line in any file, stays that way.
        $inline = ($document !== '{}' && ! str_contains($document, "\n"))
            || ($last !== null && ! str_contains(substr($json, $open, $last['start'] - $open), "\n"));

        if ($inline) {
            $added = ($last === null ? '' : ',')
                .($key === null ? '' : '"'.$key.'":')
                .json_encode($value, JSON_UNESCAPED_SLASHES);

            return substr_replace($json, $added, $last['end'] ?? $open + 1, 0);
        }

        $eol = str_contains($json, "\r\n") ? "\r\n" : "\n";
        $unit = preg_match('/^[ \t]+/m', $json, $found) === 1 ? $found[0] : '    ';
        $outer = $this->indentAt($json, $open);
        $indent = $last === null ? $outer.$unit : $this->indentAt($json, $last['start']);

        // json_encode indents by four spaces; its strings never span lines.
        $pretty = preg_replace_callback(
            '/^(?: {4})+/m',
            fn (array $spaces): string => str_repeat($unit, intdiv(strlen($spaces[0]), 4)),
            (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)
        );

        $added = $eol.$indent
            .($key === null ? '' : '"'.$key.'": ')
            .str_replace("\n", $eol.$indent, (string) $pretty);

        return $last === null
            // Replaces whatever space sat between the empty brackets.
            ? substr_replace($json, $added.$eol.$outer, $open + 1, $close - $open - 2)
            : substr_replace($json, ','.$added, $last['end'], 0);
    }

    /**
     * Removes one element of an array, with the comma that went with it.
     *
     * @param  array{start: int, end: int, items: array<int|string, mixed>}  $array
     */
    private function remove(string $json, array $array, int $index): string
    {
        $items = array_values($array['items']);

        [$from, $to] = match (true) {
            count($items) === 1 => [$array['start'] + 1, $array['end'] - 1],
            $index === count($items) - 1 => [$items[$index - 1]['end'], $items[$index]['end']],
            default => [$items[$index]['start'], $items[$index + 1]['start']],
        };

        return substr_replace($json, '', $from, $to - $from);
    }

    private function indentAt(string $json, int $offset): string
    {
        $newline = strrpos(substr($json, 0, $offset), "\n");
        preg_match('/\G[ \t]*/', $json, $indent, 0, $newline === false ? 0 : $newline + 1);

        return $indent[0];
    }
}
