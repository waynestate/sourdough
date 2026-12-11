<?php

declare(strict_types=1);

namespace Waynestate\Sourdough\Tests;

use PHPUnit\Framework\TestCase;

/**
 * The versions a newcomer reads come from the code. The bundled Squire kit's
 * truth is templates/squire/manifest.json, and the Preflight pin's truth is
 * the component tags in .gitlab-ci.yml. This test fails when the README or
 * the docs overview names a kit or pin version that drifted from those
 * files, so a feed that moves the kit cannot leave the prose behind.
 */
final class DocsVersionDriftTest extends TestCase
{
    private const ROOT = __DIR__ . '/..';

    /** The bundled kit's truth: templates/squire/manifest.json. */
    private const MANIFEST = 'templates/squire/manifest.json';

    /** The pages a newcomer reads, whose kit statements this test guards. */
    private const PAGES = ['README.md', 'docs/index.md'];

    public function test_the_bundled_kit_statements_name_the_manifest_version(): void
    {
        $version = $this->manifestVersion();

        foreach (self::PAGES as $page) {
            $text = self::read($page);
            preg_match_all("/Squire (\d+\.\d+\.\d+)'s kit/", $text, $matches);
            $this->assertNotEmpty($matches[1], $page . ' names the bundled kit');

            foreach (array_unique($matches[1]) as $named) {
                $this->assertSame(
                    $version,
                    $named,
                    $page . ' says the copy is Squire ' . $named . "'s kit, but " . self::MANIFEST . ' is ' . $version
                        . '. Move the sentence with the kit.',
                );
            }
        }
    }

    public function test_the_preflight_pin_named_in_the_overview_is_a_ci_component_tag(): void
    {
        $text = self::read('docs/index.md');
        preg_match_all('/Preflight (\d+\.\d+\.\d+) pins/', $text, $matches);
        $this->assertNotEmpty($matches[1], 'docs/index.md names the Preflight pin');

        $ci = self::read('.gitlab-ci.yml');
        foreach (array_unique($matches[1]) as $named) {
            $this->assertMatchesRegularExpression(
                '/preflight\/[a-z0-9-]+@' . preg_quote($named, '/') . '(?![0-9.])/',
                $ci,
                'docs/index.md says Preflight ' . $named . ' pins, but .gitlab-ci.yml pins no component at that tag.',
            );
        }
    }

    private function manifestVersion(): string
    {
        $manifest = json_decode(self::read(self::MANIFEST), true);
        $this->assertIsArray($manifest, self::MANIFEST . ' is valid JSON');
        $version = $manifest['version'] ?? null;
        $this->assertIsString($version, self::MANIFEST . ' carries a version');

        return $version;
    }

    private static function read(string $path): string
    {
        return str_replace("\r\n", "\n", (string) file_get_contents(self::ROOT . '/' . $path));
    }
}
