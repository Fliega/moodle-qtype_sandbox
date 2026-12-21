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

namespace qtype_sandbox;

use qtype_sandbox\runtime\shell\filesystem;
use qtype_sandbox\runtime\shell\shell_error;

#[\PHPUnit\Framework\Attributes\CoversClass(filesystem::class)]
/**
 * Tests for the virtual filesystem.
 *
 * @package    qtype_sandbox
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \qtype_sandbox\runtime\shell\filesystem
 */
final class shell_filesystem_test extends \basic_testcase {
    /**
     * Paths are resolved against the working directory without leaving the root.
     */
    public function test_resolve(): void {
        $fs = new filesystem();
        $this->assertSame('/home/student/a', $fs->resolve('a'));
        $this->assertSame('/home/student', $fs->resolve('~'));
        $this->assertSame('/home/b', $fs->resolve('.././b/'));
        $this->assertSame('/', $fs->resolve('../../../../..'));
        $this->assertSame('/etc/x', $fs->resolve('//etc///x'));
    }

    /**
     * Seed entries create missing parents, and a deletion removes a whole tree.
     */
    public function test_seed(): void {
        $fs = filesystem::from_seed(['files' => [
            ['path' => '/home/student/d/e/f.txt', 'content' => 'x', 'mode' => '0640'],
            ['path' => '/home/student/g', 'type' => 'dir'],
        ]]);
        $this->assertTrue($fs->is_dir('/home/student/d/e'));
        $this->assertTrue($fs->is_dir('/home/student/g'));
        $this->assertSame(0640, $fs->get('/home/student/d/e/f.txt')['mode']);
        $fs->apply_seed(['files' => [['path' => '/home/student/d', 'delete' => true]]]);
        $this->assertFalse($fs->exists('/home/student/d/e/f.txt'));
    }

    /**
     * Entries without an owner belong to the user inside the home directory and to root elsewhere.
     */
    public function test_default_owner(): void {
        $fs = filesystem::from_seed(['user' => 'ana', 'files' => [
            ['path' => '/home/ana/notes/a.txt', 'content' => 'x'],
            ['path' => '/etc/app/app.conf', 'content' => 'x'],
        ]]);
        $this->assertSame('/home/ana', $fs->cwd);
        $owners = ['/home/ana' => 'ana', '/home/ana/notes' => 'ana', '/home/ana/notes/a.txt' => 'ana', '/home' => 'root',
            '/etc/app' => 'root', '/etc/app/app.conf' => 'root'];
        foreach ($owners as $path => $owner) {
            $this->assertSame($owner, $fs->get($path)['owner'], $path);
        }
    }

    /**
     * An owner may be written as user:group; the browser filesystem reads the same fixture in tests/js/shell_seed.mjs.
     */
    public function test_seed_owner_and_group(): void {
        $fixture = json_decode(file_get_contents(__DIR__ . '/fixtures/shell_seed_owners.json'), true, 16, JSON_THROW_ON_ERROR);
        $fs = filesystem::from_seed($fixture['seed']);
        foreach ($fixture['expected'] as $path => $expected) {
            $node = $fs->get($path);
            $this->assertSame($expected, $node['owner'] . ':' . $node['group'], $path);
        }
    }

    /**
     * Files of others follow the owner, group and other permission bits; root may do everything.
     */
    public function test_permissions(): void {
        $fs = new filesystem();
        $node = ['type' => 'file', 'mode' => 0640, 'owner' => 'root', 'group' => 'staff', 'content' => ''];
        $this->assertFalse($fs->can($node, 'r'));
        $fs->groups = ['student', 'staff'];
        $this->assertTrue($fs->can($node, 'r'));
        $this->assertFalse($fs->can($node, 'w'));
        $fs->user = 'root';
        $this->assertTrue($fs->can($node, 'w'));
    }

    /**
     * A directory without execute permission hides what is inside.
     */
    public function test_blocked_directory(): void {
        $fs = filesystem::from_seed(['files' => [
            ['path' => '/srv/private', 'type' => 'dir', 'mode' => '0700', 'owner' => 'root', 'group' => 'root'],
            ['path' => '/srv/private/open.txt', 'content' => 'x', 'mode' => '0644', 'owner' => 'root', 'group' => 'root'],
        ]]);
        $this->assertTrue($fs->is_blocked('/srv/private/open.txt'));
        $this->expectException(shell_error::class);
        $this->expectExceptionMessage('Permission denied');
        $fs->read('/srv/private/open.txt', 'open.txt');
    }

    /**
     * The number of files, their total size and the depth of the tree are limited.
     */
    public function test_limits(): void {
        $fs = filesystem::from_seed(['files' => [['path' => '/home/student', 'type' => 'dir']]]);
        $operations = [
            'File name too long' => fn() => $fs->resolve(str_repeat('a/', filesystem::MAX_PATH)),
            'too long' => fn() => $fs->mkdir('/home/student' . str_repeat('/a', filesystem::MAX_LEVELS), true, 'a'),
            'No space left' => fn() => $fs->write('/home/student/big', str_repeat('x', filesystem::MAX_BYTES + 1), false, 'big'),
        ];
        foreach ($operations as $message => $operation) {
            try {
                $operation();
                $this->fail('No error: ' . $message);
            } catch (shell_error $e) {
                $this->assertStringContainsString($message, $e->getMessage());
            }
        }
        $this->expectException(shell_error::class);
        for ($i = 0; $i <= filesystem::MAX_NODES; $i++) {
            $fs->write('/home/student/f' . $i, '', false, 'f');
        }
    }
}
