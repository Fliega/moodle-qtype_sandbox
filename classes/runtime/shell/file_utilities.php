<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

declare(strict_types=1);

namespace qtype_sandbox\runtime\shell;

/**
 * Utilities that list, create, change and remove files.
 *
 * The virtual filesystem has no timestamps, so ls and stat show a fixed date.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class file_utilities {
    /** @var string Date shown by ls -l. */
    private const DATE = 'Jan  1 00:00';

    /** @var int Size ls and stat report for a directory. */
    private const DIR_SIZE = 4096;

    /**
     * The ls utility.
     *
     * @param command $cmd
     * @return void
     */
    public static function ls(command $cmd): void {
        $cmd->parse_options('alA1RdhSrFptgoin', ['all' => 'a', 'almost-all' => 'A', 'recursive' => 'R', 'directory' => 'd',
            'human-readable' => 'h', 'reverse' => 'r', 'classify' => 'F'], 2);
        $files = [];
        $dirs = [];
        foreach ($cmd->args ?: ['.'] as $name) {
            $path = $cmd->fs->resolve($name);
            $node = $cmd->fs->get($path);
            if ($cmd->fs->is_blocked($path)) {
                $cmd->error("cannot access '" . $name . "': Permission denied", 2);
            } else if ($node === null) {
                $cmd->error("cannot access '" . $name . "': No such file or directory", 2);
            } else if ($node['type'] === 'dir' && !$cmd->has('d')) {
                $dirs[$name] = $path;
            } else {
                $files[$name] = $path;
            }
        }
        $cmd->out(self::ls_entries($cmd, self::ls_sort($cmd, $files)));
        ksort($dirs, SORT_STRING);
        if ($cmd->has('r')) {
            $dirs = array_reverse($dirs, true);
        }
        $header = count($cmd->args) > 1 || $cmd->has('R');
        $first = !$files;
        foreach ($dirs as $name => $path) {
            self::ls_directory($cmd, (string)$name, $path, $header, $first);
            $first = false;
        }
    }

    /**
     * List one directory, and its subdirectories with -R.
     *
     * @param command $cmd
     * @param string $name Name to show.
     * @param string $path
     * @param bool $header Whether to print the name first.
     * @param bool $first Whether nothing was printed before.
     * @return void
     */
    private static function ls_directory(command $cmd, string $name, string $path, bool $header, bool $first): void {
        $cmd->shell->tick();
        if (!$cmd->fs->can($cmd->fs->get($path), 'r')) {
            $cmd->error("cannot open directory '" . $name . "': Permission denied", 2);
            return;
        }
        $entries = $cmd->has('a') ? ['.' => $path, '..' => filesystem::dirname($path)] : [];
        foreach ($cmd->fs->list($path) as $child) {
            if ($child[0] !== '.' || $cmd->has('aA')) {
                $entries[$child] = filesystem::normalize($child, $path);
            }
        }
        $entries = self::ls_sort($cmd, $entries);
        $cmd->out($header ? ($first ? '' : "\n") . $name . ":\n" : '');
        if ($cmd->has('lgon')) {
            $blocks = 0;
            foreach ($entries as $entry) {
                $blocks += (int)ceil(self::size($cmd->fs->get($entry)) / 4096) * 4;
            }
            $cmd->out('total ' . ($cmd->has('h') ? self::human($blocks * 1024) : $blocks) . "\n");
        }
        $cmd->out(self::ls_entries($cmd, $entries));
        if (!$cmd->has('R')) {
            return;
        }
        foreach ($entries as $child => $entry) {
            if ($child !== '.' && $child !== '..' && $cmd->fs->is_dir($entry)) {
                self::ls_directory($cmd, rtrim($name, '/') . '/' . $child, $entry, true, false);
            }
        }
    }

    /**
     * Sort ls entries by name or size.
     *
     * @param command $cmd
     * @param array $entries Paths keyed by the name to show.
     * @return array
     */
    private static function ls_sort(command $cmd, array $entries): array {
        ksort($entries, SORT_STRING);
        if ($cmd->has('S')) {
            uasort($entries, fn($a, $b): int => self::size($cmd->fs->get($b)) <=> self::size($cmd->fs->get($a)));
        }
        return $cmd->has('r') ? array_reverse($entries, true) : $entries;
    }

    /**
     * Format ls entries, one per line.
     *
     * @param command $cmd
     * @param array $entries Paths keyed by the name to show.
     * @return string
     */
    private static function ls_entries(command $cmd, array $entries): string {
        $rows = [];
        $widths = [0, 0, 0, 0];
        foreach ($entries as $name => $path) {
            $node = $cmd->fs->get($path);
            $isdir = $node['type'] === 'dir';
            $suffix = $isdir && $cmd->has('Fp') ? '/' : '';
            if (!$isdir && $cmd->has('F') && ($node['mode'] & 0111)) {
                $suffix = '*';
            }
            $size = self::size($node);
            $row = [(string)self::links($cmd->fs, $path), $cmd->has('g') ? '' : $node['owner'],
                $cmd->has('o') ? '' : $node['group'], $cmd->has('h') ? self::human($size) : (string)$size];
            foreach ($row as $i => $text) {
                $widths[$i] = max($widths[$i], strlen($text));
            }
            $rows[] = [filesystem::mode_string($node), $row, $name . $suffix];
        }
        $out = '';
        foreach ($rows as [$mode, $row, $name]) {
            if ($cmd->has('lgon')) {
                $out .= $mode . ' ' . str_pad($row[0], $widths[0], ' ', STR_PAD_LEFT) . ' '
                    . ($widths[1] ? str_pad($row[1], $widths[1]) . ' ' : '')
                    . ($widths[2] ? str_pad($row[2], $widths[2]) . ' ' : '')
                    . str_pad($row[3], $widths[3], ' ', STR_PAD_LEFT) . ' ' . self::DATE . ' ';
            }
            $out .= $name . "\n";
        }
        return $out;
    }

    /**
     * Size of a node in bytes.
     *
     * @param array $node
     * @return int
     */
    public static function size(array $node): int {
        return $node['type'] === 'dir' ? self::DIR_SIZE : strlen($node['content']);
    }

    /**
     * Hard link count of a node: 1 for files, 2 plus the number of subdirectories for directories.
     *
     * @param filesystem $fs
     * @param string $path
     * @return int
     */
    private static function links(filesystem $fs, string $path): int {
        if (!$fs->is_dir($path)) {
            return 1;
        }
        $count = 2;
        foreach ($fs->list($path) as $name) {
            $count += $fs->is_dir(filesystem::normalize($name, $path)) ? 1 : 0;
        }
        return $count;
    }

    /**
     * Human-readable size, rounded up like ls -h.
     *
     * @param int $size
     * @return string
     */
    private static function human(int $size): string {
        if ($size < 1024) {
            return (string)$size;
        }
        $value = $size;
        $unit = -1;
        while ($value >= 1024) {
            $value /= 1024;
            $unit++;
        }
        $text = $value < 10 ? sprintf('%.1F', ceil($value * 10) / 10) : (string)(int)ceil($value);
        return $text . 'KMGT'[$unit];
    }

    /**
     * The stat utility.
     *
     * @param command $cmd
     * @return void
     */
    public static function stat(command $cmd): void {
        $cmd->parse_options('c:L', ['format' => 'c', 'printf' => 'c']);
        $cmd->need_operands(1);
        $format = $cmd->value('c');
        foreach ($cmd->args as $name) {
            $path = $cmd->fs->resolve($name);
            $node = $cmd->fs->get($path);
            if ($node === null || $cmd->fs->is_blocked($path)) {
                $cmd->error("cannot statx '" . $name . "': "
                    . ($node === null ? 'No such file or directory' : 'Permission denied'));
                continue;
            }
            $type = $node['type'] === 'dir' ? 'directory' : ($node['content'] === '' ? 'regular empty file' : 'regular file');
            $values = ['%a' => decoct($node['mode']), '%A' => filesystem::mode_string($node), '%U' => $node['owner'],
                '%G' => $node['group'], '%s' => (string)self::size($node), '%n' => $name, '%F' => $type,
                '%h' => (string)self::links($cmd->fs, $path), '%N' => "'" . $name . "'", '%%' => '%'];
            if ($format !== null) {
                $cmd->out(strtr($format, $values) . "\n");
                continue;
            }
            $cmd->out('  File: ' . $name . "\n  Size: " . $values['%s'] . "\t" . $type . "\nAccess: ("
                . sprintf('%04o', $node['mode']) . '/' . $values['%A'] . ')  Uid: ' . $node['owner'] . '  Gid: '
                . $node['group'] . "\n");
        }
    }

    /**
     * The chmod utility.
     *
     * @param command $cmd
     * @return void
     */
    public static function chmod(command $cmd): void {
        // A mode such as -w looks like an option.
        if (isset($cmd->args[0]) && preg_match('/^-[rwxXst]+$/', $cmd->args[0])) {
            array_unshift($cmd->args, '--');
        }
        $cmd->parse_options('Rvcf', ['recursive' => 'R']);
        $cmd->need_operands(2);
        $spec = array_shift($cmd->args);
        if (!preg_match('/^([0-7]{1,4}|[ugoa]*([-+=]([rwxXst]*|[ugo]))+(,[ugoa]*([-+=]([rwxXst]*|[ugo]))+)*)$/', $spec)) {
            throw new shell_error("invalid mode: '" . $spec . "'");
        }
        foreach (self::targets($cmd, $cmd->args, "cannot access '%s': No such file or directory") as [$path, $name]) {
            $node = $cmd->fs->get($path);
            if ($cmd->fs->user !== 'root' && $node['owner'] !== $cmd->fs->user) {
                $cmd->error("changing permissions of '" . $name . "': Operation not permitted");
                continue;
            }
            $cmd->fs->update_meta($path, ['mode' => self::apply_mode($spec, $node)]);
        }
    }

    /**
     * Existing paths named by operands, with everything below them when -R was given.
     *
     * @param command $cmd
     * @param string[] $names
     * @param string $missing Error format for a missing path.
     * @return array List of [path, name to show].
     */
    private static function targets(command $cmd, array $names, string $missing): array {
        $targets = [];
        foreach ($names as $name) {
            $path = $cmd->fs->resolve($name);
            if (!$cmd->fs->exists($path) || $cmd->fs->is_blocked($path)) {
                $cmd->error(sprintf($cmd->fs->exists($path) ? "cannot access '%s': Permission denied" : $missing, $name));
                continue;
            }
            $targets[] = [$path, $name];
            if ($cmd->has('R') && $cmd->fs->is_dir($path)) {
                foreach ($cmd->fs->walk($path) as $child) {
                    $targets[] = [$child, rtrim($name, '/') . '/' . ltrim(substr($child, strlen($path)), '/')];
                }
            }
        }
        return $targets;
    }

    /**
     * New mode of a node for a chmod specification.
     *
     * @param string $spec Octal or symbolic mode.
     * @param array $node
     * @return int
     */
    public static function apply_mode(string $spec, array $node): int {
        if (preg_match('/^[0-7]+$/', $spec)) {
            // Like GNU chmod, a short octal mode keeps setuid and setgid of a directory.
            $keep = $node['type'] === 'dir' && strlen($spec) < 5 ? $node['mode'] & 06000 : 0;
            return (int)octdec($spec) | $keep;
        }
        $mode = $node['mode'];
        foreach (explode(',', $spec) as $clause) {
            preg_match('/^([ugoa]*)(.*)$/', $clause, $m);
            // Without a "who" part the umask (022) limits the bits.
            $limit = $m[1] === '' ? 07755 : 07777;
            $who = $m[1] === '' || str_contains($m[1], 'a') ? 'ugo' : $m[1];
            preg_match_all('/([-+=])([rwxXstugo]*)/', $m[2], $actions, PREG_SET_ORDER);
            foreach ($actions as [, $op, $perms]) {
                $bits = 0;
                $cleared = 0;
                foreach (['u' => 6, 'g' => 3, 'o' => 0] as $class => $shift) {
                    if (str_contains($who, $class)) {
                        $bits |= self::mode_bits($perms, $class, $shift, $mode, $node['type'] === 'dir');
                        $cleared |= 7 << $shift;
                        $cleared |= $node['type'] === 'dir' ? 0 : ['u' => 04000, 'g' => 02000, 'o' => 0][$class];
                    }
                }
                $bits &= $limit;
                $mode = match ($op) {
                    '+' => $mode | $bits,
                    '-' => $mode & ~$bits,
                    default => ($mode & ~$cleared) | $bits,
                };
            }
        }
        return $mode;
    }

    /**
     * Permission bits for one class of a symbolic mode.
     *
     * @param string $perms Letters rwxXst, or one of ugo to copy from.
     * @param string $class One of u, g, o.
     * @param int $shift Bit offset of the class.
     * @param int $mode Current mode.
     * @param bool $isdir
     * @return int
     */
    private static function mode_bits(string $perms, string $class, int $shift, int $mode, bool $isdir): int {
        $copy = ['u' => 6, 'g' => 3, 'o' => 0];
        if (isset($copy[$perms])) {
            return (($mode >> $copy[$perms]) & 7) << $shift;
        }
        $bits = 0;
        foreach (['r' => 4, 'w' => 2, 'x' => 1] as $letter => $bit) {
            $bits |= str_contains($perms, $letter) ? $bit << $shift : 0;
        }
        if (str_contains($perms, 'X') && ($isdir || ($mode & 0111))) {
            $bits |= 1 << $shift;
        }
        if (str_contains($perms, 's')) {
            $bits |= ['u' => 04000, 'g' => 02000, 'o' => 0][$class];
        }
        return $bits | (str_contains($perms, 't') && $class === 'o' ? 01000 : 0);
    }

    /**
     * The chown utility.
     *
     * @param command $cmd
     * @return void
     */
    public static function chown(command $cmd): void {
        $cmd->parse_options('Rvcfh', ['recursive' => 'R']);
        $cmd->need_operands(2);
        $spec = array_shift($cmd->args);
        if (!preg_match('/^([A-Za-z_][\w-]*\$?)?(?:[:.]([A-Za-z_][\w-]*)?)?$/', $spec, $m)) {
            throw new shell_error("invalid user: '" . $spec . "'");
        }
        $changes = [];
        if (($m[1] ?? '') !== '') {
            $changes['owner'] = $m[1];
            if (str_ends_with($spec, ':')) {
                $changes['group'] = $m[1];
            }
        }
        if (($m[2] ?? '') !== '') {
            $changes['group'] = $m[2];
        }
        self::change_owner($cmd, $changes);
    }

    /**
     * The chgrp utility.
     *
     * @param command $cmd
     * @return void
     */
    public static function chgrp(command $cmd): void {
        $cmd->parse_options('Rvcfh', ['recursive' => 'R']);
        $cmd->need_operands(2);
        self::change_owner($cmd, ['group' => array_shift($cmd->args)]);
    }

    /**
     * Change owner and group of the operands.
     *
     * Only root may give files away; an owner may choose one of their own groups.
     *
     * @param command $cmd
     * @param array $changes Keys owner and group.
     * @return void
     */
    private static function change_owner(command $cmd, array $changes): void {
        $what = isset($changes['owner']) ? 'ownership' : 'group';
        foreach (self::targets($cmd, $cmd->args, "cannot access '%s': No such file or directory") as [$path, $name]) {
            $node = $cmd->fs->get($path);
            $allowed = $cmd->fs->user === 'root' || ($node['owner'] === $cmd->fs->user
                && ($changes['owner'] ?? $node['owner']) === $node['owner']
                && in_array($changes['group'] ?? $node['group'], array_merge($cmd->fs->groups, [$node['group']]), true));
            if (!$allowed) {
                $cmd->error('changing ' . $what . " of '" . $name . "': Operation not permitted");
                continue;
            }
            $cmd->fs->update_meta($path, $changes);
        }
    }

    /**
     * The mkdir utility.
     *
     * @param command $cmd
     * @return void
     */
    public static function mkdir(command $cmd): void {
        $cmd->parse_options('pm:v', ['parents' => 'p', 'mode' => 'm']);
        $cmd->need_operands(1);
        $mode = $cmd->value('m');
        if ($mode !== null && !preg_match('/^([0-7]{3,4}|[ugoa]*[-+=][rwxXst]*(,[ugoa]*[-+=][rwxXst]*)*)$/', $mode)) {
            throw new shell_error("invalid mode '" . $mode . "'");
        }
        foreach ($cmd->args as $name) {
            $path = $cmd->fs->resolve($name);
            $isnew = !$cmd->fs->exists($path);
            $created = [];
            for ($parent = $path; !$cmd->fs->exists($parent); $parent = filesystem::dirname($parent)) {
                $created[] = $parent === $path ? $name : filesystem::dirname($created ? end($created) : $name);
            }
            if (self::attempt($cmd, fn() => $cmd->fs->mkdir($path, $cmd->has('p'), $name)) && $cmd->has('v')) {
                foreach (array_reverse($created) as $shown) {
                    $cmd->out("mkdir: created directory '" . $shown . "'\n");
                }
            }
            if ($mode !== null && $isnew && $cmd->fs->exists($path)) {
                $node = $cmd->fs->get($path);
                $node['mode'] = 0777;
                $cmd->fs->update_meta($path, ['mode' => self::apply_mode($mode, $node)]);
            }
        }
    }

    /**
     * Run a filesystem operation and report its error without stopping the command.
     *
     * @param command $cmd
     * @param callable $operation
     * @return bool Whether it succeeded.
     */
    private static function attempt(command $cmd, callable $operation): bool {
        $cmd->shell->check_time();
        try {
            $operation();
            return true;
        } catch (limit_error $e) {
            throw $e;
        } catch (shell_error $e) {
            $cmd->error($e->getMessage());
            return false;
        }
    }

    /**
     * The rmdir utility.
     *
     * @param command $cmd
     * @return void
     */
    public static function rmdir(command $cmd): void {
        $cmd->parse_options('pv', ['parents' => 'p']);
        $cmd->need_operands(1);
        foreach ($cmd->args as $name) {
            $path = $cmd->fs->resolve($name);
            $shown = rtrim($name, '/');
            $depth = $cmd->has('p') ? substr_count(trim($name, '/'), '/') + 1 : 1;
            while ($depth-- > 0 && self::attempt($cmd, fn() => $cmd->fs->rmdir($path, $shown))) {
                $path = filesystem::dirname($path);
                $shown = (string)substr($shown, 0, (int)strrpos($shown, '/'));
            }
        }
    }

    /**
     * The rm utility.
     *
     * @param command $cmd
     * @return void
     */
    public static function rm(command $cmd): void {
        $cmd->parse_options('rRfdiv', ['recursive' => 'r', 'force' => 'f', 'dir' => 'd']);
        if (!$cmd->args && $cmd->has('f')) {
            return;
        }
        $cmd->need_operands(1);
        foreach ($cmd->args as $name) {
            $path = $cmd->fs->resolve($name);
            if (!$cmd->fs->exists($path) && $cmd->has('f')) {
                continue;
            }
            if (in_array(filesystem::basename(rtrim($name, '/')), ['.', '..'], true)) {
                $cmd->error("refusing to remove '.' or '..' directory: skipping '" . $name . "'");
                continue;
            }
            if ($cmd->has('d') && $cmd->fs->is_dir($path) && !$cmd->fs->list($path)) {
                self::attempt($cmd, fn() => $cmd->fs->rmdir($path, $name));
                continue;
            }
            self::attempt($cmd, fn() => $cmd->fs->remove($path, $cmd->has('rR'), $name));
            if ($cmd->has('v') && !$cmd->fs->exists($path)) {
                $cmd->out("removed '" . $name . "'\n");
            }
        }
    }

    /**
     * Resolve the operands of cp and mv into pairs of source and target.
     *
     * @param command $cmd
     * @return array List of [source name, target name].
     * @throws shell_error When the target has to be a directory and is not.
     */
    private static function transfers(command $cmd): array {
        $target = $cmd->value('t');
        if ($target === null) {
            if (count($cmd->args) < 2) {
                throw new shell_error($cmd->args ? "missing destination file operand after '" . $cmd->args[0] . "'"
                    : 'missing file operand');
            }
            $target = array_pop($cmd->args);
        }
        $isdir = $cmd->fs->is_dir($cmd->fs->resolve($target)) && !$cmd->has('T');
        if (!$isdir && (count($cmd->args) > 1 || $cmd->value('t') !== null)) {
            throw new shell_error("target '" . $target . "' is not a directory");
        }
        $pairs = [];
        foreach ($cmd->args as $source) {
            $name = filesystem::basename($cmd->fs->resolve($source));
            $pairs[] = [$source, $isdir ? rtrim($target, '/') . '/' . ltrim($name, '/') : $target];
        }
        return $pairs;
    }

    /**
     * The cp utility.
     *
     * @param command $cmd
     * @return void
     */
    public static function cp(command $cmd): void {
        $cmd->parse_options('rRapfivnt:T', ['recursive' => 'r', 'archive' => 'a', 'preserve' => 'p',
            'target-directory' => 't', 'no-clobber' => 'n', 'verbose' => 'v']);
        foreach (self::transfers($cmd) as [$source, $target]) {
            $from = $cmd->fs->resolve($source);
            $to = $cmd->fs->resolve($target);
            if ($from !== filesystem::NULL_DEVICE && !$cmd->fs->exists($from)) {
                $cmd->error("cannot stat '" . $source . "': No such file or directory");
            } else if ($cmd->fs->is_dir($from) && !$cmd->has('rRa')) {
                $cmd->error("-r not specified; omitting directory '" . $source . "'");
            } else if (str_ends_with($target, '/') && !$cmd->fs->is_dir($from) && !$cmd->fs->is_dir($to)) {
                $cmd->error("cannot create regular file '" . $target . "': Not a directory");
            } else if ($from === $to) {
                $cmd->error("'" . $source . "' and '" . $target . "' are the same file");
            } else if ($cmd->fs->is_dir($from) && str_starts_with($to . '/', rtrim($from, '/') . '/')) {
                $cmd->error("cannot copy a directory, '" . $source . "', into itself, '" . $target . "'");
            } else {
                self::copy_tree($cmd, $from, $to, $source, $target);
            }
        }
    }

    /**
     * Copy a file or a directory tree.
     *
     * @param command $cmd
     * @param string $from
     * @param string $to
     * @param string $source Name of the source to show.
     * @param string $target Name of the target to show.
     * @return void
     */
    private static function copy_tree(command $cmd, string $from, string $to, string $source, string $target): void {
        $paths = array_merge([$from], $cmd->fs->is_dir($from) ? $cmd->fs->walk($from) : []);
        foreach ($paths as $path) {
            $tail = substr($path, strlen($from));
            $copy = $to . $tail;
            $node = $cmd->fs->get($path);
            $exists = $cmd->fs->exists($copy);
            if ($exists && $cmd->has('n')) {
                continue;
            }
            $isdir = ($node['type'] ?? 'file') === 'dir';
            if ($exists && $isdir !== $cmd->fs->is_dir($copy)) {
                $cmd->error($isdir ? "cannot overwrite non-directory '" . $target . $tail . "' with directory '" . $source
                    . $tail . "'" : "cannot overwrite directory '" . $target . $tail . "' with non-directory");
                continue;
            }
            $done = self::attempt($cmd, function () use ($cmd, $isdir, $exists, $path, $copy, $source, $target, $tail): void {
                if (!$isdir) {
                    $cmd->fs->copy_file($path, $copy, $source . $tail, $target . $tail);
                } else if (!$exists) {
                    $cmd->fs->mkdir($copy, false, $target . $tail);
                }
            });
            if (!$done || $node === null) {
                continue;
            }
            if ($cmd->has('pa')) {
                $isroot = $cmd->fs->user === 'root';
                $cmd->fs->update_meta($copy, ['mode' => $node['mode']]
                    + ($isroot ? ['owner' => $node['owner'], 'group' => $node['group']] : []));
            } else if ($isdir && !$exists) {
                $cmd->fs->update_meta($copy, ['mode' => $node['mode'] & 0755]);
            }
            if ($cmd->has('v')) {
                $cmd->out("'" . $source . $tail . "' -> '" . $target . $tail . "'\n");
            }
        }
    }

    /**
     * The mv utility.
     *
     * @param command $cmd
     * @return void
     */
    public static function mv(command $cmd): void {
        $cmd->parse_options('fivnt:T', ['force' => 'f', 'target-directory' => 't', 'no-clobber' => 'n', 'verbose' => 'v']);
        foreach (self::transfers($cmd) as [$source, $target]) {
            $from = $cmd->fs->resolve($source);
            $to = $cmd->fs->resolve($target);
            if (!$cmd->fs->exists($from)) {
                $cmd->error("cannot stat '" . $source . "': No such file or directory");
            } else if (str_ends_with($target, '/') && !$cmd->fs->is_dir($from) && !$cmd->fs->is_dir($to)) {
                $cmd->error("cannot move '" . $source . "' to '" . $target . "': Not a directory");
            } else if ($from === $to) {
                $cmd->error("'" . $source . "' and '" . $target . "' are the same file");
            } else if ($from === '/' || str_starts_with($to, $from . '/')) {
                $cmd->error("cannot move '" . $source . "' to a subdirectory of itself, '" . $target . "'");
            } else if ($cmd->fs->exists($to) && $cmd->has('n')) {
                continue;
            } else if ($cmd->fs->exists($to) && $cmd->fs->is_dir($from) !== $cmd->fs->is_dir($to)) {
                $cmd->error($cmd->fs->is_dir($from)
                    ? "cannot overwrite non-directory '" . $target . "' with directory '" . $source . "'"
                    : "cannot overwrite directory '" . $target . "' with non-directory");
            } else if ($cmd->fs->is_dir($to) && $cmd->fs->list($to)) {
                $cmd->error("cannot move '" . $source . "' to '" . $target . "': Directory not empty");
            } else if (self::attempt($cmd, fn() => $cmd->fs->rename($from, $to, $source, $target)) && $cmd->has('v')) {
                $cmd->out("renamed '" . $source . "' -> '" . $target . "'\n");
            }
        }
    }

    /**
     * The touch utility.
     *
     * @param command $cmd
     * @return void
     */
    public static function touch(command $cmd): void {
        $cmd->parse_options('camd:t:r:', ['no-create' => 'c', 'date' => 'd', 'reference' => 'r']);
        $cmd->need_operands(1);
        foreach ($cmd->args as $name) {
            $path = $cmd->fs->resolve($name);
            if ($cmd->fs->is_dir($path) || ($cmd->has('c') && !$cmd->fs->exists($path))) {
                continue;
            }
            try {
                $cmd->fs->write($path, '', true, $name);
            } catch (limit_error $e) {
                throw $e;
            } catch (shell_error $e) {
                $cmd->error("cannot touch '" . $name . "': " . substr($e->getMessage(), strlen($name) + 2));
            }
        }
    }

    /**
     * The tee utility.
     *
     * @param command $cmd
     * @return void
     */
    public static function tee(command $cmd): void {
        $cmd->parse_options('ai', ['append' => 'a']);
        $data = $cmd->stdin->read_all();
        foreach ($cmd->args as $name) {
            self::attempt($cmd, fn() => $cmd->fs->write($cmd->fs->resolve($name), $data, $cmd->has('a'), $name));
        }
        $cmd->out($data);
    }

    /**
     * The basename utility.
     *
     * @param command $cmd
     * @return void
     */
    public static function basename(command $cmd): void {
        $cmd->parse_options('as:z', ['multiple' => 'a', 'suffix' => 's'], 1, false);
        $cmd->need_operands(1);
        $suffix = $cmd->value('s', '');
        $names = $cmd->args;
        if (!$cmd->has('as')) {
            if (count($names) > 2) {
                throw new shell_error("extra operand '" . $names[2] . "'");
            }
            $suffix = $names[1] ?? '';
            $names = [$names[0]];
        }
        foreach ($names as $name) {
            $base = rtrim($name, '/');
            $base = $base === '' && $name !== '' ? '/' : substr($base, (int)strrpos('/' . $base, '/'));
            if ($suffix !== '' && $base !== $suffix && str_ends_with($base, $suffix)) {
                $base = substr($base, 0, -strlen($suffix));
            }
            $cmd->out($base . "\n");
        }
    }

    /**
     * The dirname utility.
     *
     * @param command $cmd
     * @return void
     */
    public static function dirname(command $cmd): void {
        $cmd->parse_options('z');
        $cmd->need_operands(1);
        foreach ($cmd->args as $name) {
            $trimmed = rtrim($name, '/');
            $pos = strrpos($trimmed, '/');
            if ($trimmed === '' && $name !== '') {
                $dir = '/';
            } else {
                $dir = $pos === false ? '.' : (rtrim(substr($trimmed, 0, $pos), '/') ?: '/');
            }
            $cmd->out($dir . "\n");
        }
    }
}
