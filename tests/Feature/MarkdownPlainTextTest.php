<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\MarkdownService;
use Tests\TestCase;

final class MarkdownPlainTextTest extends TestCase
{
    public function test_plain_assignments_keep_their_text(): void
    {
        $text = 'config=5 version=1 online=true only = 2 connection=local';
        $this->assertSame($text, app(MarkdownService::class)->render($text));
    }

    public function test_markdown_and_untrusted_html_stay_separate(): void
    {
        $result = app(MarkdownService::class)->render('**config=5** <a href="https://example.com" onclick="bad()">link</a> <img onerror="bad()">');
        $this->assertStringContainsString('<strong>config=5</strong>', $result);
        $this->assertStringContainsString('<a href="https://example.com">link</a>', $result);
        $this->assertStringNotContainsString('onclick=', $result);
        $this->assertStringNotContainsString('onerror=', $result);
        $this->assertStringNotContainsString('<img', $result);
    }
}
