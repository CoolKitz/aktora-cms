<?php
// SPDX-FileCopyrightText: 2026-present Mauro Vallotti
// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace Aktora\Wp;

final class Hooks
{
    /** @var array<string, array<int, array<string, array{cb: callable, args: int, plugin: ?string}>>> */
    private array $hooks = [];
    /** @var array<string,int> */
    private array $done = [];
    /** @var list<string> */
    private array $stack = [];

    public function __construct(private ?Runtime $runtime = null)
    {
    }

    public function add(string $tag, callable $cb, int $priority = 10, int $acceptedArgs = 1): bool
    {
        // Remember which plugin registered the callback so file/data-dir checks apply to the right plugin when it runs.
        $this->hooks[$tag][$priority][self::id($cb)] = ['cb' => $cb, 'args' => $acceptedArgs, 'plugin' => $this->runtime?->currentPlugin];
        return true;
    }

    /**
     * @param array{cb: callable, args: int, plugin: ?string} $entry
     * @param list<mixed> $args
     */
    private function invoke(array $entry, array $args): mixed
    {
        $rt = $this->runtime;
        $previous = $rt?->currentPlugin;
        if ($rt !== null && $entry['plugin'] !== null) {
            $rt->currentPlugin = $entry['plugin'];
        }
        try {
            return ($entry['cb'])(...array_slice($args, 0, max(0, $entry['args'])));
        } finally {
            if ($rt !== null) {
                $rt->currentPlugin = $previous;
            }
        }
    }

    /** @param array{cb: callable, args: int, plugin: ?string} $entry */
    private function permitted(array $entry, string $tag): bool
    {
        return $this->runtime === null || $this->runtime->permitsHook($entry['plugin'], $tag);
    }

    public function remove(string $tag, callable $cb, int $priority = 10): bool
    {
        $id = self::id($cb);
        if (isset($this->hooks[$tag][$priority][$id])) {
            unset($this->hooks[$tag][$priority][$id]);
            return true;
        }
        return false;
    }

    public function removeAll(string $tag, int|false $priority = false): void
    {
        if ($priority === false) {
            unset($this->hooks[$tag]);
        } else {
            unset($this->hooks[$tag][$priority]);
        }
    }

    public function has(string $tag, ?callable $cb = null): bool|int
    {
        if (empty($this->hooks[$tag])) {
            return false;
        }
        if ($cb === null) {
            return true;
        }
        $id = self::id($cb);
        foreach ($this->hooks[$tag] as $priority => $cbs) {
            if (isset($cbs[$id])) {
                return $priority;
            }
        }
        return false;
    }

    /**
     * @param list<mixed> $args
     * @psalm-taint-specialize generic pass-through: taint must follow each call site, not merge across all filters
     */
    public function apply(string $tag, mixed $value, array $args = []): mixed
    {
        $this->done[$tag] = ($this->done[$tag] ?? 0) + 1;
        if (empty($this->hooks[$tag])) {
            return $value;
        }
        $this->stack[] = $tag;
        ksort($this->hooks[$tag]);
        try {
            foreach ($this->hooks[$tag] as $cbs) {
                foreach ($cbs as $entry) {
                    if (!$this->permitted($entry, $tag)) {
                        continue; // a filter without permission leaves the value as it was
                    }
                    $value = $this->invoke($entry, array_merge([$value], $args));
                }
            }
        } finally {
            array_pop($this->stack);
        }
        return $value;
    }

    /** @param list<mixed> $args */
    public function doAction(string $tag, array $args = []): void
    {
        $this->done[$tag] = ($this->done[$tag] ?? 0) + 1;
        if (empty($this->hooks[$tag])) {
            return;
        }
        $this->stack[] = $tag;
        ksort($this->hooks[$tag]);
        try {
            foreach ($this->hooks[$tag] as $cbs) {
                foreach ($cbs as $entry) {
                    if ($this->permitted($entry, $tag)) {
                        $this->invoke($entry, $args);
                    }
                }
            }
        } finally {
            array_pop($this->stack);
        }
    }

    /** @return list<?string> the plugins that added callbacks to the hook (null: Aktora itself) */
    public function owners(string $tag): array
    {
        $out = [];
        foreach ($this->hooks[$tag] ?? [] as $cbs) {
            foreach ($cbs as $entry) {
                $out[] = $entry['plugin'];
            }
        }
        return $out;
    }

    /**
     * Runs only the callbacks one plugin added to an action (a plugin's own address answers with that plugin only).
     * @param list<mixed> $args
     */
    public function doActionFor(string $tag, ?string $plugin, array $args = []): void
    {
        if ($plugin === null || empty($this->hooks[$tag])) {
            return;
        }
        ksort($this->hooks[$tag]);
        $this->stack[] = $tag;
        try {
            foreach ($this->hooks[$tag] as $cbs) {
                foreach ($cbs as $entry) {
                    if ($entry['plugin'] === $plugin && $this->permitted($entry, $tag)) {
                        $this->invoke($entry, $args);
                    }
                }
            }
        } finally {
            array_pop($this->stack);
        }
    }

    public function did(string $tag): int
    {
        return $this->done[$tag] ?? 0;
    }

    public function current(): ?string
    {
        return $this->stack[count($this->stack) - 1] ?? null;
    }

    public function doing(?string $tag): bool
    {
        return $tag === null ? $this->stack !== [] : in_array($tag, $this->stack, true);
    }

    private static function id(callable $cb): string
    {
        if (is_string($cb)) {
            return $cb;
        }
        if (is_array($cb)) {
            return (is_object($cb[0]) ? spl_object_hash($cb[0]) : $cb[0]) . '::' . $cb[1];
        }
        return spl_object_hash($cb);
    }
}
