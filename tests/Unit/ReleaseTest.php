<?php

declare(strict_types=1);

namespace Mothtrap\Tests\Unit;

use Mothtrap\Release;
use PHPUnit\Framework\TestCase;

final class ReleaseTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/mothtrap-release-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/.git/refs/heads', 0777, true);
        putenv('MOTHTRAP_RELEASE');
        putenv('RUSTYBAR_RELEASE');
    }

    protected function tearDown(): void
    {
        putenv('MOTHTRAP_RELEASE');
        putenv('RUSTYBAR_RELEASE');
        self::removeTree($this->dir);
    }

    private static function removeTree(string $path): void
    {
        if (is_file($path)) {
            unlink($path);

            return;
        }
        if (! is_dir($path)) {
            return;
        }
        foreach (array_diff((array) scandir($path), ['.', '..']) as $entry) {
            self::removeTree($path . '/' . $entry);
        }
        rmdir($path);
    }

    public function test_the_environment_variable_wins(): void
    {
        putenv('MOTHTRAP_RELEASE=shop@2.4.0');
        file_put_contents($this->dir . '/.git/HEAD', str_repeat('a', 40));

        self::assertSame('shop@2.4.0', Release::detect($this->dir));
    }

    public function test_the_old_environment_variable_is_a_fallback(): void
    {
        putenv('RUSTYBAR_RELEASE=shop@2.3.0');
        file_put_contents($this->dir . '/.git/HEAD', str_repeat('a', 40));

        self::assertSame('shop@2.3.0', Release::detect($this->dir));
        self::assertTrue(Release::usesDeprecatedEnv());

        putenv('MOTHTRAP_RELEASE=shop@2.4.0');

        self::assertSame('shop@2.4.0', Release::detect($this->dir));
        self::assertFalse(Release::usesDeprecatedEnv());
    }

    public function test_a_detached_head_gives_the_short_sha(): void
    {
        file_put_contents($this->dir . '/.git/HEAD', "a1b2c3d4e5f60718293a4b5c6d7e8f9012345678\n");

        self::assertSame('a1b2c3d', Release::detect($this->dir));
    }

    public function test_a_branch_ref_gives_its_commit(): void
    {
        file_put_contents($this->dir . '/.git/HEAD', "ref: refs/heads/main\n");
        file_put_contents($this->dir . '/.git/refs/heads/main', "0123456789abcdef0123456789abcdef01234567\n");

        self::assertSame('0123456', Release::detect($this->dir));
    }

    public function test_a_packed_ref_gives_its_commit(): void
    {
        file_put_contents($this->dir . '/.git/HEAD', "ref: refs/heads/main\n");
        file_put_contents($this->dir . '/.git/packed-refs', "# pack-refs with: peeled\nfedcba9876543210fedcba9876543210fedcba98 refs/heads/main\n");

        self::assertSame('fedcba9', Release::detect($this->dir));
    }

    public function test_a_worktree_follows_the_gitdir_file(): void
    {
        $worktree = $this->dir . '/wt';
        mkdir($worktree);
        mkdir($this->dir . '/.git/worktrees/wt', 0777, true);
        file_put_contents($worktree . '/.git', 'gitdir: ' . $this->dir . '/.git/worktrees/wt');
        file_put_contents($this->dir . '/.git/worktrees/wt/HEAD', "ref: refs/heads/feature\n");
        file_put_contents($this->dir . '/.git/worktrees/wt/commondir', "../..\n");
        file_put_contents($this->dir . '/.git/refs/heads/feature', "1111111222222233333334444444555555566666\n");

        self::assertSame('1111111', Release::detect($worktree));
    }

    public function test_no_git_folder_gives_null(): void
    {
        self::assertNull(Release::detect(sys_get_temp_dir() . '/no-such-folder-' . bin2hex(random_bytes(4))));
        self::assertNull(Release::detect(null));
    }
}
