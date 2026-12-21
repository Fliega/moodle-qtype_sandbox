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
 * In-memory virtual filesystem with POSIX-like permissions.
 *
 * Nodes are kept in a flat map keyed by absolute path. The structure, the permission rules and the
 * error messages match amd/src/shell/filesystem.js exactly, because the server replays student commands against
 * this class to grade what the student saw in the browser.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class filesystem {
    /** @var int Maximum number of nodes, to keep replays bounded. */
    public const MAX_NODES = 5000;

    /** @var int Maximum total size of all file contents in bytes. */
    public const MAX_BYTES = 8388608;

    /** @var int Longest path that can be used, in bytes. */
    public const MAX_PATH = 4096;

    /** @var int Largest number of nested directories. */
    public const MAX_LEVELS = 100;

    /** @var string Path that discards writes and reads as empty. */
    public const NULL_DEVICE = '/dev/null';

    /** @var array<string, array> Nodes keyed by absolute path. */
    private array $nodes = [];

    /** @var int Current total content size. */
    private int $bytes = 0;

    /** @var string Name of the user running commands. */
    public string $user = 'student';

    /** @var string[] Groups of the user. */
    public array $groups = ['student'];

    /** @var string Home directory. */
    public string $home = '/home/student';

    /** @var string Hostname shown in the prompt. */
    public string $hostname = 'sandbox';

    /** @var string Initial working directory. */
    public string $cwd = '/home/student';

    /**
     * Create an empty filesystem that only contains the root directory.
     */
    public function __construct() {
        $this->nodes['/'] = ['type' => 'dir', 'mode' => 0755, 'owner' => 'root', 'group' => 'root', 'content' => ''];
    }

    /**
     * Build a filesystem from a seed definition.
     *
     * @param array $seed Decoded seed: user, groups, home, cwd, hostname, files[].
     * @return self
     * @throws shell_error When the seed exceeds the limits.
     */
    public static function from_seed(array $seed): self {
        $fs = new self();
        $fs->apply_seed($seed);
        return $fs;
    }

    /**
     * Apply a seed (or a seed overlay) to this filesystem.
     *
     * Entries with "delete": true remove a path, so hidden datasets can extend the primary seed.
     *
     * @param array $seed
     * @return void
     * @throws shell_error When the seed exceeds the limits.
     */
    public function apply_seed(array $seed): void {
        if (isset($seed['user']) && is_string($seed['user']) && $seed['user'] !== '') {
            $this->user = $seed['user'];
            $this->groups = [$seed['user']];
            $this->home = $seed['user'] === 'root' ? '/root' : '/home/' . $seed['user'];
            $this->cwd = $this->home;
        }
        if (isset($seed['groups']) && is_array($seed['groups'])) {
            $this->groups = array_values(array_unique(array_merge([$this->user], array_map('strval', $seed['groups']))));
        }
        if (isset($seed['home']) && is_string($seed['home']) && $seed['home'] !== '') {
            $this->home = self::normalize($seed['home'], '/');
            $this->cwd = $this->home;
        }
        if (isset($seed['hostname']) && is_string($seed['hostname']) && $seed['hostname'] !== '') {
            $this->hostname = preg_replace('/[^A-Za-z0-9.-]/', '', $seed['hostname']) ?: 'sandbox';
        }
        $this->ensure_home();
        $files = $seed['files'] ?? [];
        if (!is_array($files)) {
            $files = [];
        }
        foreach ($files as $entry) {
            if (!is_array($entry) || !isset($entry['path']) || !is_string($entry['path'])) {
                continue;
            }
            $path = self::normalize($entry['path'], '/');
            if (!empty($entry['delete'])) {
                $this->force_remove($path);
                continue;
            }
            $type = ($entry['type'] ?? 'file') === 'dir' ? 'dir' : 'file';
            $mode = self::parse_mode($entry['mode'] ?? null, $type === 'dir' ? 0755 : 0644);
            $owner = isset($entry['owner']) && is_string($entry['owner']) && $entry['owner'] !== '' ? $entry['owner']
                : $this->default_owner($path);
            // An owner written as user:group, as chown takes it, sets both.
            [$owner, $ownergroup] = array_pad(explode(':', $owner, 2), 2, '');
            $owner = $owner !== '' ? $owner : $this->default_owner($path);
            $ownergroup = $ownergroup !== '' ? $ownergroup : $owner;
            $group = isset($entry['group']) && is_string($entry['group']) && $entry['group'] !== '' ? $entry['group'] : $ownergroup;
            $this->force_parents($path);
            $content = $type === 'file' ? (string)($entry['content'] ?? '') : '';
            $this->set_node($path, ['type' => $type, 'mode' => $mode, 'owner' => $owner, 'group' => $group,
                'content' => $content]);
        }
        $this->ensure_home();
        if (isset($seed['cwd']) && is_string($seed['cwd']) && $seed['cwd'] !== '') {
            $cwd = self::normalize($seed['cwd'], $this->home);
            if (($this->nodes[$cwd]['type'] ?? '') === 'dir') {
                $this->cwd = $cwd;
            }
        }
        if (($this->nodes[$this->cwd]['type'] ?? '') !== 'dir') {
            $this->cwd = $this->home;
        }
    }

    /**
     * Create the home directory if it does not exist. It belongs to the user, like on a real system.
     *
     * @return void
     */
    private function ensure_home(): void {
        if (!isset($this->nodes[$this->home])) {
            $this->force_parents($this->home);
            $this->set_node($this->home, ['type' => 'dir', 'mode' => 0755, 'owner' => $this->user, 'group' => $this->user,
                'content' => '']);
        }
    }

    /**
     * Owner of a seed entry that names none: the user inside the home directory, root elsewhere.
     *
     * @param string $path
     * @return string
     */
    private function default_owner(string $path): string {
        return $path === $this->home || str_starts_with($path, rtrim($this->home, '/') . '/') ? $this->user : 'root';
    }

    /**
     * Parse an octal mode given as string or number.
     *
     * @param mixed $mode
     * @param int $default
     * @return int
     */
    public static function parse_mode(mixed $mode, int $default): int {
        if (is_int($mode)) {
            return $mode & 07777;
        }
        if (is_string($mode) && preg_match('/^[0-7]{3,4}$/', $mode)) {
            return octdec($mode) & 07777;
        }
        return $default;
    }

    /**
     * Normalise a path against a working directory, resolving . and .. segments.
     *
     * @param string $path
     * @param string $cwd
     * @return string
     */
    public static function normalize(string $path, string $cwd): string {
        if ($path === '' || $path[0] !== '/') {
            $path = rtrim($cwd, '/') . '/' . $path;
        }
        $parts = [];
        foreach (explode('/', $path) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                array_pop($parts);
                continue;
            }
            $parts[] = $part;
        }
        return '/' . implode('/', $parts);
    }

    /**
     * Resolve a user-supplied path, expanding ~ to the home directory.
     *
     * @param string $path
     * @return string
     * @throws shell_error When the path is too long.
     */
    public function resolve(string $path): string {
        if (strlen($path) > self::MAX_PATH) {
            throw new shell_error(substr($path, 0, 40) . '...: File name too long');
        }
        if ($path === '~' || str_starts_with($path, '~/')) {
            $path = $this->home . substr($path, 1);
        }
        return self::normalize($path, $this->cwd);
    }

    /**
     * Parent directory of a normalised path.
     *
     * @param string $path
     * @return string
     */
    public static function dirname(string $path): string {
        if ($path === '/') {
            return '/';
        }
        $pos = strrpos($path, '/');
        return $pos === 0 ? '/' : substr($path, 0, (int)$pos);
    }

    /**
     * Last segment of a normalised path.
     *
     * @param string $path
     * @return string
     */
    public static function basename(string $path): string {
        if ($path === '/') {
            return '/';
        }
        return substr($path, (int)strrpos($path, '/') + 1);
    }

    /**
     * Get a node or null.
     *
     * @param string $path Normalised path.
     * @return array|null
     */
    public function get(string $path): ?array {
        return $this->nodes[$path] ?? null;
    }

    /**
     * Whether a path exists.
     *
     * @param string $path Normalised path.
     * @return bool
     */
    public function exists(string $path): bool {
        return isset($this->nodes[$path]);
    }

    /**
     * Whether a path is a directory.
     *
     * @param string $path Normalised path.
     * @return bool
     */
    public function is_dir(string $path): bool {
        return ($this->nodes[$path]['type'] ?? '') === 'dir';
    }

    /**
     * Whether a path is a regular file.
     *
     * @param string $path Normalised path.
     * @return bool
     */
    public function is_file(string $path): bool {
        return ($this->nodes[$path]['type'] ?? '') === 'file';
    }

    /**
     * Check the permission bits of a node for the current user.
     *
     * @param array $node
     * @param string $perm One of r, w, x.
     * @return bool
     */
    public function can(array $node, string $perm): bool {
        $bit = ['r' => 4, 'w' => 2, 'x' => 1][$perm];
        if ($this->user === 'root') {
            return $perm !== 'x' || $node['type'] === 'dir' || ($node['mode'] & 0111) !== 0;
        }
        if ($node['owner'] === $this->user) {
            return (($node['mode'] >> 6) & $bit) !== 0;
        }
        if (in_array($node['group'], $this->groups, true)) {
            return (($node['mode'] >> 3) & $bit) !== 0;
        }
        return ($node['mode'] & $bit) !== 0;
    }

    /**
     * Whether a parent directory without execute permission hides a path from the current user.
     *
     * @param string $path Normalised path.
     * @return bool
     */
    public function is_blocked(string $path): bool {
        while ($path !== '/') {
            $path = self::dirname($path);
            $node = $this->nodes[$path] ?? null;
            if ($node !== null && $node['type'] === 'dir' && !$this->can($node, 'x')) {
                return true;
            }
        }
        return false;
    }

    /**
     * Sorted names of the entries of a directory (C locale byte order).
     *
     * @param string $dir Normalised directory path.
     * @return string[]
     */
    public function list(string $dir): array {
        $prefix = $dir === '/' ? '/' : $dir . '/';
        $names = [];
        $plen = strlen($prefix);
        foreach ($this->nodes as $path => $unused) {
            if ($path !== '/' && strncmp($path, $prefix, $plen) === 0 && !str_contains(substr($path, $plen), '/')) {
                $names[] = substr($path, $plen);
            }
        }
        sort($names, SORT_STRING);
        return $names;
    }

    /**
     * All paths below a directory, depth first in sorted order (the order find uses).
     *
     * @param string $dir
     * @return string[]
     */
    public function walk(string $dir): array {
        $children = [];
        $prefix = $dir === '/' ? '/' : $dir . '/';
        foreach ($this->nodes as $path => $unused) {
            if ($path !== '/' && str_starts_with($path, $prefix)) {
                $children[self::dirname($path)][] = self::basename($path);
            }
        }
        $out = [];
        // Depth-first traversal with names sorted per directory.
        $visit = function (string $current) use (&$visit, &$children, &$out): void {
            if (!isset($children[$current])) {
                return;
            }
            $names = $children[$current];
            sort($names, SORT_STRING);
            foreach ($names as $name) {
                $path = ($current === '/' ? '' : $current) . '/' . $name;
                $out[] = $path;
                $visit($path);
            }
        };
        $visit($dir);
        return $out;
    }

    /**
     * Read a file, checking permissions.
     *
     * @param string $path Normalised path.
     * @param string $display Name used in error messages.
     * @return string
     * @throws shell_error
     */
    public function read(string $path, string $display): string {
        if ($path === self::NULL_DEVICE) {
            return '';
        }
        $node = $this->nodes[$path] ?? null;
        if ($this->is_blocked($path)) {
            throw new shell_error($display . ': Permission denied');
        }
        if ($node === null) {
            throw new shell_error($display . ': No such file or directory');
        }
        if ($node['type'] === 'dir') {
            throw new shell_error($display . ': Is a directory');
        }
        if (!$this->can($node, 'r')) {
            throw new shell_error($display . ': Permission denied');
        }
        return $node['content'];
    }

    /**
     * Write or append to a file, creating it if needed.
     *
     * @param string $path Normalised path.
     * @param string $content
     * @param bool $append
     * @param string $display Name used in error messages.
     * @return void
     * @throws shell_error
     */
    public function write(string $path, string $content, bool $append, string $display): void {
        if ($path === self::NULL_DEVICE) {
            return;
        }
        if ($this->is_blocked($path)) {
            throw new shell_error($display . ': Permission denied');
        }
        $node = $this->nodes[$path] ?? null;
        if ($node !== null) {
            if ($node['type'] === 'dir') {
                throw new shell_error($display . ': Is a directory');
            }
            if (!$this->can($node, 'w')) {
                throw new shell_error($display . ': Permission denied');
            }
            $node['content'] = $append ? $node['content'] . $content : $content;
            $this->set_node($path, $node);
            return;
        }
        $parent = $this->nodes[self::dirname($path)] ?? null;
        if ($parent === null) {
            throw new shell_error($display . ': No such file or directory');
        }
        if ($parent['type'] !== 'dir') {
            throw new shell_error($display . ': Not a directory');
        }
        if (!$this->can($parent, 'w')) {
            throw new shell_error($display . ': Permission denied');
        }
        $this->set_node($path, ['type' => 'file', 'mode' => 0644, 'owner' => $this->user,
            'group' => $this->groups[0] ?? $this->user, 'content' => $content]);
    }

    /**
     * Append to a file that was opened earlier, so permissions are not checked again.
     *
     * Nothing happens when the file was removed in the meantime.
     *
     * @param string $path Normalised path.
     * @param string $content
     * @return void
     */
    public function append(string $path, string $content): void {
        if ($this->is_file($path)) {
            $node = $this->nodes[$path];
            $node['content'] .= $content;
            $this->set_node($path, $node);
        }
    }

    /**
     * Create a directory.
     *
     * @param string $path Normalised path.
     * @param bool $parents Create missing parents and ignore existing directories (mkdir -p).
     * @param string $display
     * @return void
     * @throws shell_error
     */
    public function mkdir(string $path, bool $parents, string $display): void {
        if (isset($this->nodes[$path])) {
            if ($parents && $this->nodes[$path]['type'] === 'dir') {
                return;
            }
            throw new shell_error("cannot create directory '" . $display . "': File exists");
        }
        if (substr_count($path, '/') > self::MAX_LEVELS) {
            throw new shell_error("cannot create directory '" . $display . "': File name too long");
        }
        $parentpath = self::dirname($path);
        $parent = $this->nodes[$parentpath] ?? null;
        if ($parent === null) {
            if (!$parents) {
                throw new shell_error("cannot create directory '" . $display . "': No such file or directory");
            }
            $this->mkdir($parentpath, true, $display);
            $parent = $this->nodes[$parentpath];
        }
        if ($parent['type'] !== 'dir') {
            throw new shell_error("cannot create directory '" . $display . "': Not a directory");
        }
        if (!$this->can($parent, 'w') || $this->is_blocked($path)) {
            throw new shell_error("cannot create directory '" . $display . "': Permission denied");
        }
        $this->set_node($path, ['type' => 'dir', 'mode' => 0755, 'owner' => $this->user,
            'group' => $this->groups[0] ?? $this->user, 'content' => '']);
    }

    /**
     * Remove a file or directory tree, checking permissions on the parent.
     *
     * @param string $path Normalised path.
     * @param bool $recursive
     * @param string $display
     * @return void
     * @throws shell_error
     */
    public function remove(string $path, bool $recursive, string $display): void {
        $node = $this->nodes[$path] ?? null;
        if ($node === null) {
            throw new shell_error("cannot remove '" . $display . "': No such file or directory");
        }
        if ($path === '/') {
            throw new shell_error("it is dangerous to operate recursively on '/'");
        }
        if ($node['type'] === 'dir' && !$recursive) {
            throw new shell_error("cannot remove '" . $display . "': Is a directory");
        }
        $reason = $this->unlink_error($path);
        if ($reason === '' && $node['type'] === 'dir') {
            // Every non-empty directory in the tree must allow its entries to be removed.
            foreach ($this->walk($path) as $child) {
                $reason = $reason ?: $this->unlink_error($child);
            }
        }
        if ($reason !== '') {
            throw new shell_error("cannot remove '" . $display . "': " . $reason);
        }
        $this->force_remove($path);
    }

    /**
     * Remove an empty directory.
     *
     * @param string $path
     * @param string $display
     * @return void
     * @throws shell_error
     */
    public function rmdir(string $path, string $display): void {
        $node = $this->nodes[$path] ?? null;
        if ($node === null) {
            throw new shell_error("failed to remove '" . $display . "': No such file or directory");
        }
        if ($node['type'] !== 'dir') {
            throw new shell_error("failed to remove '" . $display . "': Not a directory");
        }
        if ($this->list($path)) {
            throw new shell_error("failed to remove '" . $display . "': Directory not empty");
        }
        $this->remove($path, true, $display);
    }

    /**
     * Why the current user may not remove or rename an entry.
     *
     * @param string $path Normalised path of an existing node.
     * @return string Empty when it is allowed.
     */
    public function unlink_error(string $path): string {
        $parent = $this->nodes[self::dirname($path)];
        if (!$this->can($parent, 'w') || $this->is_blocked($path)) {
            return 'Permission denied';
        }
        // In a sticky directory such as /tmp only the owner of the file or directory may remove it.
        $sticky = ($parent['mode'] & 01000) !== 0 && $this->user !== 'root';
        if ($sticky && $this->nodes[$path]['owner'] !== $this->user && $parent['owner'] !== $this->user) {
            return 'Operation not permitted';
        }
        return '';
    }

    /**
     * Copy one file, keeping mode and owner of an existing target like cp does.
     *
     * @param string $from Normalised path of an existing file.
     * @param string $to Normalised path of the target file.
     * @param string $fromdisplay
     * @param string $todisplay
     * @return void
     * @throws shell_error
     */
    public function copy_file(string $from, string $to, string $fromdisplay, string $todisplay): void {
        $node = $this->nodes[$from] ?? null;
        if ($node !== null && (!$this->can($node, 'r') || $this->is_blocked($from))) {
            throw new shell_error("cannot open '" . $fromdisplay . "' for reading: Permission denied");
        }
        $isnew = !isset($this->nodes[$to]);
        try {
            $this->write($to, $node['content'] ?? '', false, $todisplay);
        } catch (shell_error $e) {
            $reason = substr($e->getMessage(), strlen($todisplay) + 2);
            throw new shell_error('cannot create regular file \'' . $todisplay . "': " . $reason);
        }
        if ($isnew && $node !== null && isset($this->nodes[$to])) {
            $this->nodes[$to]['mode'] = $node['mode'] & 0755;
        }
    }

    /**
     * Move a file or directory tree to a new path, replacing an existing file.
     *
     * @param string $from Normalised path of an existing node.
     * @param string $to Normalised target path.
     * @param string $fromdisplay
     * @param string $todisplay
     * @return void
     * @throws shell_error
     */
    public function rename(string $from, string $to, string $fromdisplay, string $todisplay): void {
        $prefix = "cannot move '" . $fromdisplay . "' to '" . $todisplay . "': ";
        $parent = $this->nodes[self::dirname($to)] ?? null;
        if ($parent === null || $parent['type'] !== 'dir') {
            throw new shell_error($prefix . 'No such file or directory');
        }
        $reason = $this->unlink_error($from);
        if ($reason === '' && isset($this->nodes[$to])) {
            $reason = $this->unlink_error($to);
        }
        if ($reason !== '' || !$this->can($parent, 'w') || $this->is_blocked($to)) {
            throw new shell_error($prefix . ($reason ?: 'Permission denied'));
        }
        $moved = [];
        foreach (array_merge([$from], $this->is_dir($from) ? $this->walk($from) : []) as $path) {
            $moved[$to . substr($path, strlen($from))] = $this->nodes[$path];
        }
        $this->force_remove($to);
        $this->force_remove($from);
        foreach ($moved as $path => $node) {
            $this->set_node((string)$path, $node);
        }
    }

    /**
     * Set metadata of a node without permission checks (used by chmod/chown after their own checks).
     *
     * @param string $path
     * @param array $changes Keys mode, owner, group.
     * @return void
     */
    public function update_meta(string $path, array $changes): void {
        $node = $this->nodes[$path];
        foreach (['mode', 'owner', 'group'] as $key) {
            if (array_key_exists($key, $changes)) {
                $node[$key] = $changes[$key];
            }
        }
        $this->nodes[$path] = $node;
    }

    /**
     * Create missing parent directories owned by root.
     *
     * @param string $path
     * @return void
     */
    private function force_parents(string $path): void {
        $parent = self::dirname($path);
        if ($parent === $path || isset($this->nodes[$parent])) {
            if (isset($this->nodes[$parent]) && $this->nodes[$parent]['type'] !== 'dir') {
                $this->nodes[$parent]['type'] = 'dir';
                $this->bytes -= strlen($this->nodes[$parent]['content']);
                $this->nodes[$parent]['content'] = '';
                $this->nodes[$parent]['mode'] = 0755;
            }
            return;
        }
        $this->force_parents($parent);
        $owner = $this->default_owner($parent);
        $this->set_node($parent, ['type' => 'dir', 'mode' => 0755, 'owner' => $owner, 'group' => $owner, 'content' => '']);
    }

    /**
     * Remove a path and everything below it without checks.
     *
     * @param string $path
     * @return void
     */
    private function force_remove(string $path): void {
        if ($path === '/') {
            return;
        }
        $prefix = $path . '/';
        foreach (array_keys($this->nodes) as $key) {
            if ($key === $path || str_starts_with($key, $prefix)) {
                $this->bytes -= strlen($this->nodes[$key]['content']);
                unset($this->nodes[$key]);
            }
        }
    }

    /**
     * Store a node, enforcing the size limits.
     *
     * @param string $path
     * @param array $node
     * @return void
     * @throws shell_error When a limit is exceeded.
     */
    private function set_node(string $path, array $node): void {
        $old = isset($this->nodes[$path]) ? strlen($this->nodes[$path]['content']) : 0;
        if (!isset($this->nodes[$path]) && count($this->nodes) >= self::MAX_NODES) {
            throw new shell_error('No space left on device (too many files)');
        }
        if (substr_count($path, '/') > self::MAX_LEVELS) {
            throw new shell_error('File name too long');
        }
        $newbytes = $this->bytes - $old + strlen($node['content']);
        if ($newbytes > self::MAX_BYTES) {
            throw new shell_error('No space left on device');
        }
        $this->bytes = $newbytes;
        $this->nodes[$path] = $node;
    }

    /**
     * Format a mode as ls shows it, for example -rw-r--r--.
     *
     * @param array $node
     * @return string
     */
    public static function mode_string(array $node): string {
        $s = $node['type'] === 'dir' ? 'd' : '-';
        $m = $node['mode'];
        foreach ([6, 3, 0] as $shift) {
            $bits = ($m >> $shift) & 7;
            $s .= ($bits & 4) ? 'r' : '-';
            $s .= ($bits & 2) ? 'w' : '-';
            $s .= ($bits & 1) ? 'x' : '-';
        }
        if ($m & 04000) {
            $s[3] = ($m & 0100) ? 's' : 'S';
        }
        if ($m & 02000) {
            $s[6] = ($m & 010) ? 's' : 'S';
        }
        if ($m & 01000) {
            $s[9] = ($m & 01) ? 't' : 'T';
        }
        return $s;
    }

    /**
     * Snapshot of the whole tree, sorted by path, for grading and for restoring the browser state.
     *
     * @return array
     */
    public function snapshot(): array {
        $paths = array_keys($this->nodes);
        sort($paths, SORT_STRING);
        $files = [];
        foreach ($paths as $path) {
            if ($path === '/') {
                continue;
            }
            $node = $this->nodes[$path];
            $entry = ['path' => $path, 'type' => $node['type'], 'mode' => sprintf('%04o', $node['mode']),
                'owner' => $node['owner'], 'group' => $node['group']];
            if ($node['type'] === 'file') {
                $entry['content'] = $node['content'];
            }
            $files[] = $entry;
        }
        return ['user' => $this->user, 'groups' => $this->groups, 'home' => $this->home, 'hostname' => $this->hostname,
            'cwd' => $this->cwd, 'files' => $files];
    }
}
