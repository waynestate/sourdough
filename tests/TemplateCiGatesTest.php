<?php

declare(strict_types=1);

namespace Waynestate\Sourdough\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every shape's pipeline carries its gates (BEST_PRACTICES 4.15, 6.4, 6.5
 * and 2.6): a bill of materials, an accessibility gate over the app's own
 * rendered pages, the guards around deploy credentials, and, on the Laravel
 * shapes, the migrations run against a real MySQL 5.6.51. They come from
 * Preflight's sbom, a11y, secret-detection and mysql56-migrate components,
 * so this test
 * holds the wiring around them, not the jobs themselves. The per-shape
 * generator tests call assertBakedPipelineGates() on a baked app, so a
 * shape that loses a gate fails twice: once here, once where it is baked.
 * A loaf that skips the proofing basket still looks like bread, right up
 * until somebody cuts it.
 */
final class TemplateCiGatesTest extends TestCase
{
    /** The shapes whose overlay ships a front end, and so a frontend job. */
    private const FRONT_END_SHAPES = ['laravel-blade-vue', 'laravel-inertia', 'raw-vue'];

    /** The pages each shape renders for the gate: the home page, and the signed-in page where the shape has one. */
    private const PATHS = [
        'raw' => ['/'],
        'raw-vue' => ['/'],
        'laravel-blade' => ['/', '/dashboard'],
        'laravel-blade-vue' => ['/', '/dashboard'],
        'laravel-inertia' => ['/', '/dashboard'],
    ];

    /** The deploy template, verbatim: no merge request pipelines, protected refs only. */
    private const DEPLOY = ".deploy:\n  stage: deploy\n  resource_group: deploy\n  interruptible: false\n  rules:\n"
        . "    - if: \$CI_PIPELINE_SOURCE == \"merge_request_event\"\n      when: never\n"
        . "    - if: \$CI_COMMIT_REF_PROTECTED == \"true\"\n";

    /** @return iterable<string, array{string}> */
    public static function pipelines(): iterable
    {
        foreach (glob(dirname(__DIR__) . '/templates/*/.gitlab-ci.yml') ?: [] as $file) {
            yield basename(dirname($file)) => [$file];
        }
    }

    public function testEveryShapeIsCovered(): void
    {
        $shapes = array_keys(iterator_to_array(self::pipelines()));
        sort($shapes);
        self::assertSame(array_keys(self::sorted(self::PATHS)), $shapes);

        // A shape whose overlay ships package.json must have its own pipeline,
        // or it inherits one with no frontend job and the gate gets no build.
        foreach (glob(dirname(__DIR__) . '/templates/*/package.json') ?: [] as $package) {
            self::assertFileExists(dirname($package) . '/.gitlab-ci.yml', basename(dirname($package)) . ' ships a front end');
        }
    }

    #[DataProvider('pipelines')]
    public function testTemplateCarriesTheGates(string $file): void
    {
        $shape = basename(dirname($file));
        self::assertBakedPipelineGates(self::read($file), $shape);
    }

    /**
     * A pipeline schedule is the generated app's nightly run: the workflow
     * ends in `when: always`, so a schedule reruns the whole pipeline, the
     * PHP 8.3, 8.4, 8.5 and 8.6 test matrix included (BEST_PRACTICES 4.13). Since
     * D-177 the workflow skips the merge request pipeline too, and nothing
     * else.
     */
    #[DataProvider('pipelines')]
    public function testScheduledPipelinesRunTheTestMatrix(string $file): void
    {
        $shape = basename(dirname($file));
        $ci = self::read($file);
        $message = "$shape: a pipeline schedule is the generated app's nightly run";

        // The php-test component is what a scheduled run carries: the whole
        // test matrix, not a trimmed job.
        self::assertStringContainsString('/preflight/php-test@', $ci, $message . ': the pipeline includes Preflight\'s php-test component');

        // The workflow block reads from `workflow:` to the next top-level
        // key; it must skip no pipeline but the merge request one, and its
        // last rule runs every pipeline, scheduled ones included.
        $workflow = self::workflowBlock($ci);
        $withoutMergeRequests = str_replace(
            "    - if: \$CI_PIPELINE_SOURCE == \"merge_request_event\"\n      when: never\n",
            '',
            $workflow,
        );
        self::assertStringNotContainsString(
            'when: never',
            $withoutMergeRequests,
            $message . ': the workflow block must not skip any pipeline but the merge request one (D-177)',
        );
        self::assertMatchesRegularExpression(
            '/-\s+when:\s*always\s*$/',
            $workflow,
            $message . ': the workflow\'s last rule must be `- when: always`',
        );

        // And no rule anywhere in the file may turn a scheduled pipeline off.
        $lines = explode("\n", $ci);
        foreach ($lines as $i => $line) {
            if (preg_match('/\$CI_PIPELINE_SOURCE\s*==\s*"schedule"/', $line)) {
                foreach ([$lines[$i + 1] ?? '', $lines[$i + 2] ?? ''] as $next) {
                    self::assertStringNotContainsString('when: never', $next, $message . ': a scheduled pipeline must not be skipped');
                }
            }
        }
    }

    /**
     * The a11y-pages job's script is one block, the same in every shape;
     * only the lines that boot each shape's server differ.
     */
    public function testEveryShapeSavesItsPagesWithTheSameScript(): void
    {
        $blocks = [];
        foreach (self::pipelines() as $shape => [$file]) {
            $job = self::job(self::read($file), 'a11y-pages');
            // The Laravel shapes carry an earlier block that sets .env, so
            // take the block that saves the pages, the one with the origin.
            preg_match_all('/^    - \|\n((?:      .*\n|\n)+)/m', $job, $matches);
            $snapshot = null;
            foreach ($matches[1] as $match) {
                if (str_contains($match, 'origin=http')) {
                    $snapshot = $match;
                    break;
                }
            }
            self::assertNotNull($snapshot, "$shape: the a11y-pages job has its snapshot block");
            $blocks[$shape] = (string) $snapshot;
            if (in_array($shape, ['laravel-blade', 'laravel-inertia', 'laravel-blade-vue'], true)) {
                self::assertStringContainsString('setenv SESAME_FAKE_ALLOWED true', $job, "$shape: the a11y-pages job asks for the local sign-in");
            } else {
                // The raw app has no dotenv loader: the server gets the local
                // settings (APP_ENV=local, SESAME_FAKE_ALLOWED=true) from
                // .env.example, never from the pipeline's own variables.
                self::assertStringContainsString("    - set -a; . ./.env.example; set +a\n    - php -S 127.0.0.1:8080 -t public", $job, "$shape: the a11y-pages job serves with .env.example's local sign-in");
                self::assertStringNotContainsString('APP_ENV:', $job, "$shape: the pipeline sets no environment of its own");
            }
        }

        self::assertCount(1, array_unique($blocks), 'the snapshot block differs between shapes');
        $block = (string) reset($blocks);
        self::assertStringContainsString('curl -sf -o /dev/null "$origin/up"', $block, 'waits for HELMET\'s /up');
        self::assertStringContainsString("find a11y-site -name '*.php' -delete", $block, 'never ships PHP source in the artifact');
        self::assertStringContainsString('-b .a11y-cookies -c .a11y-cookies', $block, 'one cookie jar keeps the fake sign-in');
    }

    /** The raw shapes fetch the same WayneUI release the front controller names. */
    public function testRawShapeFetchesTheWayneUiReleaseTheAppNames(): void
    {
        $index = (string) file_get_contents(dirname(__DIR__) . '/templates/raw/public/index.php');
        $url = self::capture('#https://wayneui\.apps\.wayne\.edu/v2/releases/[0-9.]+/wayne-ui\.php#', $index, 'the raw front controller names a WayneUI release')[0];

        $job = self::job(self::read(dirname(__DIR__) . '/templates/raw/.gitlab-ci.yml'), 'a11y-pages');
        self::assertStringContainsString('test -f public/wayne-ui.php || curl -fsSL -o public/wayne-ui.php ' . $url . "\n", $job);
    }

    /**
     * The credential rule allows the job-token line and refuses a stored
     * secret: a glpat token in the value, a bare literal, or a reference to
     * anything other than the job's own token.
     */
    public function testCredentialRuleAllowsOnlyTheJobTokenReference(): void
    {
        $jobToken = "  COMPOSER_AUTH: '{\"http-basic\":{\"git.wayne.edu\":{\"username\":\"gitlab-ci-token\",\"password\":\"\$CI_JOB_TOKEN\"}}}'";
        self::assertSame([], self::credentialLines($jobToken), 'the job-token COMPOSER_AUTH line stores no secret');

        $glpat = "  COMPOSER_AUTH: '{\"http-basic\":{\"git.wayne.edu\":{\"username\":\"x\",\"password\":\"glpat-abc123\"}}}'";
        self::assertSame([$glpat], self::credentialLines($glpat), 'a glpat token in the value is refused');

        $literal = '  DEPLOY_TOKEN: abc123';
        self::assertSame([$literal], self::credentialLines($literal), 'a literal value on a credential key is refused');

        $expanded = "  DEPLOY_TOKEN:\n    value: abc123";
        self::assertSame(['  DEPLOY_TOKEN:'], self::credentialLines($expanded), 'a credential key in the expanded form is refused');

        $otherRef = '  DB_PASSWORD: $DB_PASSWORD_FROM_VARS';
        self::assertSame([$otherRef], self::credentialLines($otherRef), 'a reference to anything but the job token is refused');
    }

    /**
     * Assert the gates on one pipeline, template or baked. Public so the
     * per-shape generator tests can hold the baked file to the same rules.
     */
    public static function assertBakedPipelineGates(string $ci, string $shape): void
    {
        $ci = str_replace("\r\n", "\n", $ci);
        $includes = self::includes($ci);

        // 4.15: Preflight's sbom component (Composer), on the shape's proxy rule.
        self::assertArrayHasKey('sbom', $includes, "$shape: includes Preflight's sbom component");
        self::assertStringContainsString('image_prefix: "${IMAGE_PREFIX}"', $includes['sbom'], "$shape: sbom follows IMAGE_PREFIX");

        // 6.5: gitleaks over the checkout, blocking.
        self::assertArrayHasKey('secret-detection', $includes, "$shape: includes Preflight's secret-detection component");
        self::assertStringNotContainsString('allow_failure', $includes['secret-detection'], "$shape: secret detection blocks");

        // 2.6: the Laravel shapes run their migrations on MySQL 5.6.51 (CREED databases.md).
        if (str_starts_with($shape, 'laravel-')) {
            self::assertArrayHasKey('mysql56-migrate', $includes, "$shape: includes Preflight's mysql56-migrate component");
            self::assertStringContainsString('image_prefix: "${IMAGE_PREFIX}"', $includes['mysql56-migrate'], "$shape: mysql56-migrate follows IMAGE_PREFIX");
            self::assertStringNotContainsString('allow_failure', $includes['mysql56-migrate'], "$shape: the migrations gate blocks");
        } else {
            self::assertArrayNotHasKey('mysql56-migrate', $includes, "$shape: the raw shapes have no migrations to run");
        }

        // 6.4: the a11y component over the pages the a11y-pages job saves, at WCAG 2.2 AA, blocking.
        self::assertArrayHasKey('a11y', $includes, "$shape: includes Preflight's a11y component");
        $a11y = $includes['a11y'];
        self::assertStringContainsString("      site_dir: a11y-site\n", $a11y, "$shape: a11y checks the saved pages");
        self::assertStringContainsString('      wcag_tags: ["wcag2a", "wcag2aa", "wcag21a", "wcag21aa", "wcag22aa"]' . "\n", $a11y, "$shape: WCAG 2.2 AA");
        self::assertStringNotContainsString('allow_failure', $a11y, "$shape: the a11y gate blocks");
        $listed = json_decode(self::capture('/^      pages: (\[.*\])$/m', $a11y, "$shape: a11y lists its pages")[1], true, 512, JSON_THROW_ON_ERROR);

        $job = self::job($ci, 'a11y-pages');
        $saved = preg_split('/\s+/', trim(self::capture('/^    A11Y_PATHS: "([^"]*)"$/m', $job, "$shape: a11y-pages sets A11Y_PATHS")[1])) ?: [];
        self::assertSame($saved, $listed, "$shape: the a11y include's pages and A11Y_PATHS name the same pages");
        if (isset(self::PATHS[$shape])) {
            self::assertSame(self::PATHS[$shape], $saved, "$shape: checks the home page and the signed-in page");
        }
        self::assertStringContainsString("  extends: .composer-cache\n", $job, "$shape: a11y-pages installs on the Composer cache");
        self::assertStringContainsString("    paths:\n      - a11y-site/\n", $job, "$shape: a11y-pages hands its folder on");
        self::assertStringContainsString("\na11y:\n  needs: [a11y-pages]\n", $ci, "$shape: the a11y job waits for the pages");

        // The front-end shapes hand their build to the pages job and keep an npm SBOM.
        if (str_contains($ci, "\nfrontend:\n")) {
            $frontend = self::job($ci, 'frontend');
            self::assertStringContainsString("  needs: [frontend]\n", $job, "$shape: a11y-pages takes the frontend build");
            self::assertStringContainsString("      - public/build/\n      - sbom-npm.cdx.json\n", $frontend, "$shape: frontend keeps the build and the npm SBOM");
            // 4.10: install the lock exactly, install scripts off, then the audit gate.
            self::assertStringContainsString(
                "  script:\n    - npm ci --ignore-scripts --no-audit --no-fund\n    - npm audit --audit-level=high\n",
                $frontend,
                "$shape: frontend installs from the lock with no install scripts, then audits at high",
            );
            self::assertDoesNotMatchRegularExpression('/^    - npm (install|i)\b/m', $frontend, "$shape: frontend never resolves new versions with npm install");
            self::assertMatchesRegularExpression(
                '#^    - npm exec --yes --ignore-scripts --package=@cyclonedx/cyclonedx-npm@[0-9]+\.[0-9]+\.[0-9]+ -- cyclonedx-npm .*--validate --output-file sbom-npm\.cdx\.json$#m',
                $frontend,
                "$shape: the npm SBOM comes from CycloneDX's tool at an exact version, with no install scripts",
            );
        } else {
            self::assertNotContains($shape, self::FRONT_END_SHAPES, "$shape: a front-end shape has a frontend job");
            self::assertStringNotContainsString('needs: [frontend]', $job, "$shape: no frontend job to wait for");
        }

        // 6.5: deploys only from protected refs, never from a merge request.
        self::assertStringContainsString("\n" . self::DEPLOY, $ci, "$shape: ships the .deploy template");
        foreach (self::jobs($ci) as $name => $body) {
            if (1 === preg_match('/^  (stage: deploy|environment:)/m', $body)) {
                self::assertStringContainsString("  extends: .deploy\n", $body, "$shape: $name deploys, so it extends .deploy");
            }
        }

        // 6.5: no credential in the file. Component inputs reference only the
        // GitLab host and the proxy prefix, and no variable carries a secret.
        $includeBlock = self::includeBlock($ci);
        preg_match_all('/\$\{?([A-Za-z_][A-Za-z0-9_]*)/', $includeBlock, $refs);
        self::assertSame([], array_values(array_diff(array_unique($refs[1]), ['CI_SERVER_FQDN', 'IMAGE_PREFIX'])), "$shape: component inputs carry no variables but the host and the prefix");
        self::assertSame([], self::credentialLines($ci), "$shape: no credential is set in the file");
    }

    /**
     * Each Preflight include's input block, by component name.
     *
     * @return array<string, string>
     */
    private static function includes(string $ci): array
    {
        preg_match_all(
            '~^  - component: \$CI_SERVER_FQDN/enterprise-apps/preflight/([a-z0-9-]+)@\S+(?: # \S+)?\n((?:    [^\n]*\n)*)~m',
            $ci,
            $m,
            PREG_SET_ORDER,
        );
        $out = [];
        foreach ($m as $match) {
            $out[$match[1]] = $match[2];
        }

        return $out;
    }

    private static function includeBlock(string $ci): string
    {
        return self::capture('/^include:\n(?:  [^\n]*\n|\n)*/m', $ci, 'the pipeline has an include block')[0];
    }

    /**
     * The credential-named variable lines whose value holds a stored secret:
     * a literal value, a reference to anything but the job token, or
     * credential-looking text such as a glpat token. A value that references
     * only $CI_JOB_TOKEN carries the job's own token, which dies with the
     * pipeline, so it is allowed, including as a password: the COMPOSER_AUTH
     * line signs Composer in to git.wayne.edu with the job token as the
     * http-basic password, and no other value may sit in a password.
     *
     * @return list<string>
     */
    private static function credentialLines(string $ci): array
    {
        $offending = [];
        foreach (explode("\n", str_replace("\r\n", "\n", $ci)) as $line) {
            if (1 !== preg_match('/^\s+[A-Z0-9_]*(?:TOKEN|PASSWORD|SECRET|PRIVATE_KEY|API_KEY|AUTH)[A-Z0-9_]*:\s*(.*)$/', $line, $m)) {
                continue;
            }
            $value = trim($m[1]);
            if (1 !== preg_match_all('/\$\{?([A-Za-z_][A-Za-z0-9_]*)/', $value, $refs)) {
                $offending[] = $line;
                continue;
            }
            $onlyJobToken = [] !== $refs[1] && [] === array_diff($refs[1], ['CI_JOB_TOKEN']);
            if (1 === preg_match('/glpat-|secret/i', $value) || (1 === preg_match('/password/i', $value) && !$onlyJobToken)) {
                $offending[] = $line;
                continue;
            }
            foreach ($refs[1] as $ref) {
                if ('CI_JOB_TOKEN' !== $ref) {
                    $offending[] = $line;
                    break;
                }
            }
        }

        return $offending;
    }

    /** The `workflow:` block, from its key to the next top-level key. */
    private static function workflowBlock(string $ci): string
    {
        return self::capture('/^workflow:\n(?:(?:[ ].*\n|\n)*?)(?=^[A-Za-z0-9_-]+:)/m', $ci, 'the pipeline has a workflow block')[0];
    }

    /**
     * The first match of $pattern in $subject, failing the test when there is none.
     *
     * @return array<int, string>
     */
    private static function capture(string $pattern, string $subject, string $message): array
    {
        self::assertSame(1, preg_match($pattern, $subject, $m), $message);

        return array_map(strval(...), $m);
    }

    /** One top-level job's body. */
    private static function job(string $ci, string $name): string
    {
        $jobs = self::jobs($ci);
        self::assertArrayHasKey($name, $jobs, "the pipeline has a $name job");

        return $jobs[$name];
    }

    /**
     * The top-level jobs, name => body, hidden templates and GitLab keywords left out.
     *
     * @return array<string, string>
     */
    private static function jobs(string $ci): array
    {
        preg_match_all('/^([A-Za-z0-9_-]+):\n((?:[ ].*\n|\n)*)/m', $ci, $blocks, PREG_SET_ORDER);
        $jobs = [];
        foreach ($blocks as [, $name, $body]) {
            if (!in_array($name, ['include', 'workflow', 'variables', 'stages', 'default'], true)) {
                $jobs[$name] = $body;
            }
        }

        return $jobs;
    }

    /**
     * @param array<string, mixed> $map
     *
     * @return array<string, mixed>
     */
    private static function sorted(array $map): array
    {
        ksort($map);

        return $map;
    }

    private static function read(string $file): string
    {
        return str_replace("\r\n", "\n", (string) file_get_contents($file));
    }
}
