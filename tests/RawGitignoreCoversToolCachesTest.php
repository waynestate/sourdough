<?php

declare(strict_types=1);

namespace Waynestate\Sourdough\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Waynestate\Sourdough\Generator\RawGenerator;
use Waynestate\Sourdough\Generator\RawVueGenerator;
use Waynestate\Sourdough\PlaybookMode;

/**
 * A fresh raw app must not show untracked files after composer ci. PHPUnit writes its result cache to the
 * cacheDirectory named in phpunit.xml.dist, so the baked .gitignore has to list it (walk 4 found the raw shapes
 * leaving .phpunit.cache/ behind, which a person then committed or Booster refused as a dirty tree).
 */
final class RawGitignoreCoversToolCachesTest extends TestCase
{
    /** @var list<string> */
    private array $tempDirs = [];

    protected function tearDown(): void
    {
        foreach ($this->tempDirs as $dir) {
            $this->removeDir($dir);
        }
        $this->tempDirs = [];
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function bakes(): array
    {
        return [
            'raw, ADVISOR on' => ['raw', true],
            'raw, ADVISOR off' => ['raw', false],
            'raw-vue, ADVISOR on' => ['raw-vue', true],
            'raw-vue, ADVISOR off' => ['raw-vue', false],
        ];
    }

    #[DataProvider('bakes')]
    public function testTheBakedGitignoreCoversPhpunitsCacheDirectory(string $shape, bool $advisor): void
    {
        $target = sys_get_temp_dir() . '/sourdough-gitignore-' . bin2hex(random_bytes(8));
        $this->tempDirs[] = $target;

        if ($shape === 'raw') {
            (new RawGenerator(__DIR__ . '/../templates/raw'))->generate($target, 'My Cool App', [], PlaybookMode::Suggest, $advisor);
        } else {
            (new RawVueGenerator())->generate($target, 'My Cool App', [], PlaybookMode::Suggest, $advisor);
        }

        $phpunit = (string) file_get_contents($target . '/phpunit.xml.dist');
        if (preg_match('/cacheDirectory="([^"]+)"/', $phpunit, $match) !== 1) {
            self::fail("The {$shape} phpunit.xml.dist names no cacheDirectory");
        }
        $cache = trim($match[1], '/');

        $lines = array_map('trim', file($target . '/.gitignore', FILE_IGNORE_NEW_LINES) ?: []);
        $covered = array_intersect($lines, ['/' . $cache . '/', $cache . '/', '/' . $cache, $cache]);

        self::assertNotSame([], $covered, "The {$shape} .gitignore must list PHPUnit's cacheDirectory ({$cache}/)");
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ('.' === $entry || '..' === $entry) {
                continue;
            }
            $path = $dir . '/' . $entry;
            is_dir($path) ? $this->removeDir($path) : unlink($path);
        }
        rmdir($dir);
    }
}
