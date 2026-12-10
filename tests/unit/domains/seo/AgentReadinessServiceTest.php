<?php

namespace pragmatic\webtoolkit\tests\unit\domains\seo;

use PHPUnit\Framework\TestCase;
use pragmatic\webtoolkit\domains\seo\services\AgentReadinessService;

/**
 * Tests content negotiation and robots.txt rules for AI agents.
 */
class AgentReadinessServiceTest extends TestCase
{
    /** @return void */
    public function testOnlyRequestsThatNameMarkdownGetMarkdown(): void
    {
        self::assertTrue(AgentReadinessService::prefersMarkdown('text/markdown'));
        self::assertTrue(AgentReadinessService::prefersMarkdown('text/markdown, text/html;q=0.9, */*;q=0.8'));
        self::assertTrue(AgentReadinessService::prefersMarkdown('text/markdown, text/html'));
        self::assertTrue(AgentReadinessService::prefersMarkdown('text/x-markdown'));

        self::assertFalse(AgentReadinessService::prefersMarkdown(null));
        self::assertFalse(AgentReadinessService::prefersMarkdown('*/*'));
        self::assertFalse(AgentReadinessService::prefersMarkdown('text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8'));
        self::assertFalse(AgentReadinessService::prefersMarkdown('text/html, text/markdown'));
        self::assertFalse(AgentReadinessService::prefersMarkdown('text/html, text/markdown;q=0.5'));
        self::assertFalse(AgentReadinessService::prefersMarkdown('text/markdown;q=0'));
    }

    /** @return void */
    public function testAiCrawlerRulesFollowThePolicy(): void
    {
        self::assertSame('', AgentReadinessService::aiCrawlerRules('allow'));

        $training = AgentReadinessService::aiCrawlerRules('block-training');
        self::assertStringContainsString("User-agent: GPTBot\n", $training);
        self::assertStringContainsString("User-agent: ClaudeBot\n", $training);
        self::assertStringNotContainsString('OAI-SearchBot', $training);
        self::assertStringNotContainsString('Claude-User', $training);
        self::assertStringEndsWith("\nDisallow: /", $training);

        $all = AgentReadinessService::aiCrawlerRules('block-all');
        foreach (['GPTBot', 'ClaudeBot', 'OAI-SearchBot', 'Claude-SearchBot', 'ChatGPT-User', 'Claude-User'] as $bot) {
            self::assertStringContainsString('User-agent: ' . $bot . "\n", $all);
        }

        self::assertSame('allow', AgentReadinessService::sanitizeAiCrawlerPolicy('whatever'));
        self::assertSame('block-all', AgentReadinessService::sanitizeAiCrawlerPolicy('block-all'));
    }
}
