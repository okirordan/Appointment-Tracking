<?php

namespace Tests\Feature\EMemo;

use App\Services\EMemo\MemoSanitizer;
use Tests\TestCase;

/** Rich-text bodies are cleaned on the server; the browser editor is never trusted. */
class MemoSanitizerTest extends TestCase
{
    private function clean(string $html): string
    {
        return app(MemoSanitizer::class)->clean($html);
    }

    public function test_scripts_and_event_handlers_are_removed(): void
    {
        $html = $this->clean('<p onclick="steal()" onmouseover="x()">Hello<script>alert(document.cookie)</script></p><svg onload="x()"></svg>');

        $this->assertSame('<p>Hello</p>', $html);
    }

    public function test_links_images_frames_forms_and_styles_are_removed(): void
    {
        $html = $this->clean(
            '<p style="color:red">Text <a href="javascript:alert(1)">link</a> <a href="https://evil.example">site</a></p>'
            .'<img src="x" onerror="alert(1)"><iframe src="https://evil.example"></iframe>'
            .'<form action="/x"><input name="p"></form><object data="x"></object><style>p{}</style>'
        );

        $this->assertSame('<p>Text link site</p>', $html);
        $this->assertStringNotContainsStringIgnoringCase('javascript', $html);
    }

    public function test_memo_formatting_is_kept(): void
    {
        $html = $this->clean(
            '<p><strong>Bold</strong> <em>italic</em> <u>underline</u></p><ol type="i"><li>first</li></ol><ul><li>point</li></ul>'
            .'<blockquote><p>quoted</p></blockquote><table><tbody><tr><th colspan="2">Item</th></tr><tr><td>A</td><td>UGX 9,600,000</td></tr></tbody></table>'
        );

        foreach (['<strong>Bold</strong>', '<em>italic</em>', '<u>underline</u>', '<ol type="i">', '<ul>', '<blockquote>', '<th colspan="2">', '<td>UGX 9,600,000</td>'] as $kept) {
            $this->assertStringContainsString($kept, $html);
        }
    }

    public function test_plain_text_keeps_line_breaks_for_search(): void
    {
        $sanitizer = app(MemoSanitizer::class);

        $this->assertSame("Reference is made\nTwo & three\none", $sanitizer->text($sanitizer->clean('<p>Reference is made</p><p>Two &amp; three</p><ul><li>one</li></ul>')));
        $this->assertSame('', $sanitizer->text($sanitizer->clean('<p></p><p> </p>')));
    }
}
