<?php

declare(strict_types=1);

namespace Mothtrap\Tests\Unit;

use Mothtrap\GitInfo;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GitInfoTest extends TestCase
{
    private const SHA = 'a1b2c3d4e5f60718293a4b5c6d7e8f9012345678';

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/mothtrap-git-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/.git/refs/heads', 0777, true);
        putenv('MOTHTRAP_COMMIT');
        putenv('MOTHTRAP_REPOSITORY');
    }

    protected function tearDown(): void
    {
        putenv('MOTHTRAP_COMMIT');
        putenv('MOTHTRAP_REPOSITORY');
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

    public function test_a_loose_branch_ref_gives_the_full_sha(): void
    {
        file_put_contents($this->dir . '/.git/HEAD', "ref: refs/heads/main\n");
        file_put_contents($this->dir . '/.git/refs/heads/main', self::SHA . "\n");

        self::assertSame(self::SHA, GitInfo::commit($this->dir));
    }

    public function test_a_packed_ref_gives_the_full_sha(): void
    {
        file_put_contents($this->dir . '/.git/HEAD', "ref: refs/heads/main\n");
        file_put_contents($this->dir . '/.git/packed-refs', "# pack-refs with: peeled fully-peeled sorted\n0000000000000000000000000000000000000000 refs/heads/other\n" . self::SHA . " refs/heads/main\n^1111111111111111111111111111111111111111\n");

        self::assertSame(self::SHA, GitInfo::commit($this->dir));
    }

    public function test_a_detached_head_gives_its_sha(): void
    {
        file_put_contents($this->dir . '/.git/HEAD', self::SHA . "\n");

        self::assertSame(self::SHA, GitInfo::commit($this->dir));
    }

    public function test_a_ref_outside_refs_is_refused(): void
    {
        file_put_contents($this->dir . '/.git/HEAD', "ref: ../../etc/passwd\n");

        self::assertNull(GitInfo::commit($this->dir));
    }

    public function test_no_git_folder_gives_no_commit_and_no_repository(): void
    {
        $missing = sys_get_temp_dir() . '/no-such-folder-' . bin2hex(random_bytes(4));

        self::assertNull(GitInfo::commit($missing));
        self::assertNull(GitInfo::repository($missing));
        self::assertNull(GitInfo::detectCommit($missing));
        self::assertNull(GitInfo::detectRepository($missing));
        self::assertNull(GitInfo::detectCommit(null));
        self::assertNull(GitInfo::detectRepository(null));
    }

    /**
     * @return iterable<string, array{string, string|null}>
     */
    public static function originUrls(): iterable
    {
        yield 'ssh short form' => ['git@github.com:acme/shop.git', 'acme/shop'];
        yield 'https' => ['https://github.com/acme/shop.git', 'acme/shop'];
        yield 'https with no .git' => ['https://github.com/acme/shop', 'acme/shop'];
        yield 'https with a slash at the end' => ['https://github.com/acme/shop/', 'acme/shop'];
        yield 'https with a token' => ['https://x-access-token:secret@github.com/acme/shop.git', 'acme/shop'];
        yield 'ssh URL form' => ['ssh://git@github.com/acme/shop.git', 'acme/shop'];
        yield 'ssh URL with a port' => ['ssh://git@git.example.com:2222/acme/shop.git', 'acme/shop'];
        yield 'dots and dashes' => ['git@github.com:acme-inc/shop.web.git', 'acme-inc/shop.web'];
        yield 'a nested group' => ['https://gitlab.com/acme/team/shop.git', null];
        yield 'a local path' => ['/srv/git/shop.git', null];
        yield 'a file URL' => ['file:///srv/git/acme/shop.git', null];
        yield 'empty' => ['', null];
    }

    #[DataProvider('originUrls')]
    public function test_the_origin_url_gives_owner_and_name(string $url, ?string $expected): void
    {
        self::assertSame($expected, GitInfo::repositoryFromUrl($url));
    }

    public function test_the_repository_comes_from_the_origin_remote(): void
    {
        file_put_contents($this->dir . '/.git/config', "[core]\n\trepositoryformatversion = 0\n[remote \"upstream\"]\n\turl = git@github.com:other/fork.git\n[remote \"origin\"]\n\turl = git@github.com:acme/shop.git\n\tfetch = +refs/heads/*:refs/remotes/origin/*\n[branch \"main\"]\n\tremote = origin\n");

        self::assertSame('acme/shop', GitInfo::repository($this->dir));
    }

    public function test_the_https_origin_gives_the_same_repository(): void
    {
        file_put_contents($this->dir . '/.git/config', "[remote \"origin\"]\n\turl = https://github.com/acme/shop.git\n");

        self::assertSame('acme/shop', GitInfo::repository($this->dir));
    }

    public function test_no_origin_gives_no_repository(): void
    {
        file_put_contents($this->dir . '/.git/config', "[remote \"upstream\"]\n\turl = git@github.com:acme/shop.git\n");

        self::assertNull(GitInfo::repository($this->dir));
    }

    public function test_a_worktree_reads_the_config_of_the_main_checkout(): void
    {
        $worktree = $this->dir . '/wt';
        mkdir($worktree);
        mkdir($this->dir . '/.git/worktrees/wt', 0777, true);
        file_put_contents($worktree . '/.git', 'gitdir: ' . $this->dir . '/.git/worktrees/wt');
        file_put_contents($this->dir . '/.git/worktrees/wt/HEAD', "ref: refs/heads/feature\n");
        file_put_contents($this->dir . '/.git/worktrees/wt/commondir', "../..\n");
        file_put_contents($this->dir . '/.git/refs/heads/feature', self::SHA . "\n");
        file_put_contents($this->dir . '/.git/config', "[remote \"origin\"]\n\turl = git@github.com:acme/shop.git\n");

        self::assertSame(self::SHA, GitInfo::commit($worktree));
        self::assertSame('acme/shop', GitInfo::repository($worktree));
    }

    public function test_the_environment_variables_win_over_git(): void
    {
        file_put_contents($this->dir . '/.git/HEAD', self::SHA . "\n");
        file_put_contents($this->dir . '/.git/config', "[remote \"origin\"]\n\turl = git@github.com:acme/shop.git\n");
        putenv('MOTHTRAP_COMMIT=ffffffffffffffffffffffffffffffffffffffff');
        putenv('MOTHTRAP_REPOSITORY=acme/other');

        self::assertSame('ffffffffffffffffffffffffffffffffffffffff', GitInfo::detectCommit($this->dir));
        self::assertSame('acme/other', GitInfo::detectRepository($this->dir));
    }

    public function test_git_is_the_fallback_of_the_environment_variables(): void
    {
        file_put_contents($this->dir . '/.git/HEAD', self::SHA . "\n");
        file_put_contents($this->dir . '/.git/config', "[remote \"origin\"]\n\turl = https://github.com/acme/shop.git\n");

        self::assertSame(self::SHA, GitInfo::detectCommit($this->dir));
        self::assertSame('acme/shop', GitInfo::detectRepository($this->dir));
    }
}
