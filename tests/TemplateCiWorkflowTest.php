<?php

declare(strict_types=1);

namespace Waynestate\Sourdough\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every app shape's pipeline runs branch pipelines only and auto-cancels a
 * superseded pipeline (D-177): an open merge request no longer runs a second
 * pipeline for the same commit (GitLab's "Pipelines must succeed" check reads
 * the branch pipeline), and a newer push interrupts the older pipeline's
 * jobs, .deploy among the few that refuse. Every job still runs on every
 * push: the stack's own fast and full split (D-176) needs a nightly schedule
 * a new app may never create, so apps keep the whole proofing bench. One
 * loaf per push, and the newest one wins the rack.
 */
final class TemplateCiWorkflowTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function pipelines(): iterable
    {
        foreach (glob(dirname(__DIR__) . '/templates/*/.gitlab-ci.yml') ?: [] as $file) {
            yield basename(dirname($file)) => [$file];
        }
    }

    #[DataProvider('pipelines')]
    public function testBranchPipelinesOnlyWithAutoCancel(string $file): void
    {
        $shape = basename(dirname($file));
        $ci = self::read($file);
        $workflow = self::workflowBlock($ci);

        // 1. A newer push cancels the older pipeline's interruptible jobs.
        self::assertStringContainsString(
            "workflow:\n  auto_cancel:\n    on_new_commit: interruptible\n",
            $workflow,
            "$shape: a newer push cancels the older pipeline",
        );

        // 2. The first rule skips the merge request pipeline: the branch
        // pipeline is the one GitLab's "Pipelines must succeed" check reads.
        self::assertMatchesRegularExpression(
            '/^workflow:\n  auto_cancel:\n    on_new_commit: interruptible\n  rules:\n'
            . '    - if: \$CI_PIPELINE_SOURCE == "merge_request_event"\n      when: never\n/m',
            $workflow,
            "$shape: the first workflow rule skips the merge request pipeline",
        );

        // 3. The Dependency Proxy rule still sets IMAGE_PREFIX.
        self::assertStringContainsString(
            "    - if: \$CI_DEPENDENCY_PROXY_GROUP_IMAGE_PREFIX\n      variables:\n"
            . "        IMAGE_PREFIX: \$CI_DEPENDENCY_PROXY_GROUP_IMAGE_PREFIX\n",
            $workflow,
            "$shape: the workflow still sets IMAGE_PREFIX from the group's proxy",
        );

        // 4. The last rule runs every other pipeline, scheduled ones included.
        self::assertMatchesRegularExpression(
            '/-\s+when:\s*always\s*$/',
            $workflow,
            "$shape: the workflow's last rule must be `- when: always`",
        );

        // 5. Every job is interruptible by default...
        self::assertStringContainsString(
            "default:\n  interruptible: true\n",
            $ci,
            "$shape: every job is interruptible by default",
        );

        // ...and .deploy stays the exception.
        self::assertStringContainsString(
            ".deploy:\n  stage: deploy\n  resource_group: deploy\n  interruptible: false\n",
            $ci,
            "$shape: .deploy stays interruptible: false",
        );
    }

    private static function read(string $file): string
    {
        return str_replace("\r\n", "\n", (string) file_get_contents($file));
    }

    /** The `workflow:` block, from its key to the next top-level key. */
    private static function workflowBlock(string $ci): string
    {
        preg_match('/^workflow:\n(?:(?:[ ].*\n|\n)*?)(?=^[A-Za-z0-9_-]+:)/m', $ci, $m);
        self::assertNotEmpty($m[0] ?? '', 'the pipeline has a workflow block');

        return $m[0] ?? '';
    }
}
