<?php
declare(strict_types=1);

namespace SanctumDocs\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use SanctumDocs\Tests\TestCase;

final class MarkdownRenderTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/../../../public/includes/markdown_render.php';
    }

    private static function md(string $md, array $opts = []): string
    {
        return docsRenderMarkdown($md, $opts);
    }

    private function assertSafe(string $html): void
    {
        foreach (['<script', '<iframe', '<svg', '<object', '<embed', '<style', '<form'] as $bad) {
            $this->assertStringNotContainsStringIgnoringCase($bad, $html);
        }
        $noValues = (string)preg_replace('/"[^"]*"/', '""', $html);
        $this->assertDoesNotMatchRegularExpression('/<[^>]+\son[a-z]+\s*=/i', $noValues);
        $this->assertDoesNotMatchRegularExpression('/(?:href|src)="\s*(?:javascript|vbscript|data|file):/i', $html);
    }

    public function testEmptyAndBasicBlocks(): void
    {
        $this->assertSame('', self::md("  \n"));
        $html = self::md("# Title\n\nSome *em* **strong** ~~del~~ `code`\n\n- a\n- b\n\n1. x\n3. y\n\n> quote\n\n---\n\n- [x] done\n- [ ] open\n");
        foreach (['<h1 id="title">Title</h1>', '<em>em</em>', '<strong>strong</strong>', '<del>del</del>', '<code>code</code>',
            '<ul>', '<ol>', '<blockquote>', '<hr>', 'checked', 'contains-task-list'] as $needle) {
            $this->assertStringContainsString($needle, $html);
        }
        $this->assertStringContainsString('start="5"', self::md("5. a\n6. b\n"));
    }

    public function testTableAndFence(): void
    {
        $html = self::md("| A | B |\n|:--|--:|\n| 1 | **2** |\n\n```php\n<?php echo \"<b>\";\n```\n");
        $this->assertStringContainsString('<table>', $html);
        $this->assertStringContainsString('<th class="md-align-left">A</th>', $html);
        $this->assertStringContainsString('<td class="md-align-right"><strong>2</strong></td>', $html);
        $this->assertStringContainsString('<pre class="md-code" data-lang="php"><code class="language-php">', $html);
        $this->assertStringContainsString('&lt;b&gt;', $html);
        $this->assertStringNotContainsString('<b>', $html);
    }

    public function testCodeIsVerbatim(): void
    {
        $html = self::md("```\n[x](http://a.com) **b** \$x\$\n```\n\n`[y](http://b.com)` \$\$ not\n");
        $this->assertStringNotContainsString('<a ', $html);
        $this->assertStringNotContainsString('<strong>', $html);
        $this->assertStringNotContainsString('doc-math', $html);
    }

    public function testMermaidPlaceholder(): void
    {
        $html = self::md("```mermaid\ngraph TD; A-->B\n<script>x</script>\n```\n");
        $this->assertStringContainsString('<div class="doc-mermaid"', $html);
        $this->assertStringContainsString('graph TD; A--&gt;B', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringContainsString('(empty diagram)', self::md("```mermaid\n```\n"));
    }

    public function testMathPlaceholders(): void
    {
        $html = self::md('Inline $a<b$ and cost $5 and $6 here.');
        $this->assertStringContainsString('<span class="doc-math">a&lt;b</span>', $html);
        $this->assertStringNotContainsString('doc-math">5', $html);
        $this->assertStringNotContainsString('doc-math', self::md('x \$y\$'));
        $block = self::md("$$\n\\frac{1}{2} < 3\n$$\n");
        $this->assertStringContainsString('<div class="doc-math-display">\frac{1}{2} &lt; 3</div>', $block);
        $this->assertStringContainsString('doc-math-inline-display', self::md('see $$x^2$$ now'));
    }

    public function testTocIdsAndNav(): void
    {
        $md = "# Intro\n\n## Setup *now*\n\n## Intro\n\n> ## Quoted\n\n- ## In list\n";
        $toc = docsExtractMarkdownToc($md);
        $this->assertSame(['intro', 'setup-now', 'intro-1', 'quoted', 'in-list'], array_column($toc, 'id'));
        $this->assertSame(2, $toc[1]['level']);
        $html = self::md($md, ['collect_toc' => true, 'id_prefix' => 'h-']);
        $this->assertStringStartsWith('<nav class="doc-toc"', $html);
        $this->assertStringContainsString('<a href="#h-intro-1">Intro</a>', $html);
        $this->assertStringContainsString('<h2 id="h-setup-now">', $html);
        $this->assertStringNotContainsString('doc-toc', self::md("plain\n", ['collect_toc' => true]));
        $this->assertStringContainsString('id="section"', self::md('## !!!'));
    }

    public function testRawHtmlEscaped(): void
    {
        $evil = "<script>alert(1)</script>\n\n<iframe src=x></iframe>\n\n<img src=x onerror=alert(1)>\n\n"
            . "# <b onclick=x>h</b>\n\n[a](http://x.com \"<i onmouseover=y>\") **<u>**";
        $html = self::md($evil);
        $this->assertSafe($html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
        $this->assertStringContainsString('&lt;iframe', $html);
        $this->assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $html);
    }

    #[DataProvider('badUrls')]
    public function testDangerousLinksDropped(string $url): void
    {
        $html = self::md("[click]($url)\n\n![img]($url)\n\n<$url>");
        $this->assertSafe($html);
        $this->assertStringNotContainsString('<a ', $html);
        $this->assertStringNotContainsString('<img', $html);
    }

    public static function badUrls(): array
    {
        return array_map(static fn($u) => [$u], [
            'javascript:alert(1)', 'JaVaScRiPt:alert(1)', "java\tscript:alert(1)", '&#106;avascript:alert(1)',
            'javascript&colon;alert(1)', 'vbscript:x', 'data:text/html;base64,AAAA', 'file:///etc/passwd',
            '//evil.com/x', '\\\\evil.com', 'foo:bar', 'http:///nohost',
        ]);
    }

    public function testDataImageAndMailtoImageDropped(): void
    {
        $this->assertSame('<p>alt</p>', self::md('![alt](data:image/png;base64,AAAA)'));
        $this->assertStringNotContainsString('<img', self::md('![alt](mailto:a@b.co)'));
        $this->assertStringContainsString('<a href="mailto:a@b.co">m</a>', self::md('[m](mailto:a@b.co)'));
        $this->assertStringNotContainsString('<a ', self::md('[m](mailto:)'));
    }

    public function testAllowedUrls(): void
    {
        $html = self::md("[a](https://example.com/p?q=1 \"T\") [b](#sec) [c](rel/path.md) [d](/api/get-asset.php?id=42) ![i](/api/get-asset.php?id=7&x=1) <https://auto.example>\n\nbare http://bare.example/x, done");
        $this->assertStringContainsString('<a href="https://example.com/p?q=1" rel="noopener noreferrer" title="T">a</a>', $html);
        $this->assertStringContainsString('<a href="#sec">b</a>', $html);
        $this->assertStringContainsString('href="rel/path.md"', $html);
        $this->assertStringContainsString('href="/api/get-asset.php?id=42"', $html);
        $this->assertStringContainsString('src="/api/get-asset.php?id=7"', $html);
        $this->assertStringContainsString('href="https://auto.example"', $html);
        $this->assertStringContainsString('href="http://bare.example/x"', $html);
        $this->assertStringContainsString('<a href="#h-sec">', self::md('[b](#sec)', ['id_prefix' => 'h-']));
        // Public share scope (§11.2): images go through share.php, never a tokenised get-asset URL.
        $this->assertStringContainsString('src="/share.php?token=tok_1&amp;asset=3"', self::md('![i](/api/get-asset.php?id=3)', ['share_token' => 'tok_1']));
        $this->assertStringNotContainsString('get-asset', self::md('![i](/api/get-asset.php?id=3)', ['share_token' => 'tok_1']));
        $this->assertStringContainsString('src="/api/get-asset.php?id=3"', self::md('![i](/api/get-asset.php?id=3)', ['share_token' => 'bad token!']));
        $this->assertStringNotContainsString('token=', self::md('![i](/api/get-asset.php?id=3)', ['share_token' => 'bad token!']));
        // Admin mode ignores share_token and keeps the ACL-gated URL.
        $this->assertStringContainsString('src="/api/get-asset.php?id=3"', self::md('![i](/api/get-asset.php?id=3)', ['mode' => 'admin', 'share_token' => 'tok_1']));
        // A body copied from a share page (share form, any token) normalises to the current scope.
        $this->assertStringContainsString('src="/api/get-asset.php?id=9"', self::md('![i](/share.php?token=oldtok&asset=9)', ['mode' => 'admin']));
        $this->assertStringContainsString('src="/share.php?token=tok_1&amp;asset=9"', self::md('![i](/share.php?token=oldtok&asset=9)', ['share_token' => 'tok_1']));
        $this->assertStringContainsString('href="/share.php?token=x"', self::md('[s](/share.php?token=x)'));
        $this->assertStringContainsString('href="a%20b"', self::md('[x](<a b>)'));
    }

    public function testInlineEdgeCases(): void
    {
        $html = self::md("line1\nline2  \nline3\\\nline4");
        $this->assertStringContainsString('<br>', $html);
        $this->assertStringNotContainsString('<br>', self::md("a\nb", ['breaks' => false]));
        $this->assertStringContainsString('&lt;', self::md('\<tag\> a < b'));
        $this->assertStringContainsString('<code>a`b</code>', self::md('`` a`b ``'));
        $this->assertStringContainsString('<em><strong>x</strong></em>', self::md('***x***'));
        $this->assertStringContainsString('<p>[[Wiki]] #tag</p>', self::md('[[Wiki]] #tag'));
        $this->assertSafe(self::md("\x00\xFF bad \x1A0\x1B bytes"));
        $nested = self::md('[a [b](http://in.ner) c](http://out.er)');
        $this->assertSame(1, substr_count($nested, '<a '));
    }

    public function testDeepAndSetextAndLists(): void
    {
        $this->assertStringContainsString('<h1 id="head">Head</h1>', self::md("Head\n===\n"));
        $this->assertStringContainsString('<h2 id="sub">Sub</h2>', self::md("Sub\n---\n"));
        $html = self::md("- a\n  - b\n    - c\n\n- d\n\n  para\n");
        $this->assertSafe($html);
        $this->assertSafe(self::md(str_repeat('> ', 40) . "deep\n"));
        $this->assertSafe(self::md(str_repeat("  - x\n", 30)));
        $this->assertStringContainsString('<pre class="md-code"><code></code></pre>', self::md("~~~\n~~~\n"));
        $this->assertStringContainsString("\tx", self::md("```\n\tx\n```"));
        $this->assertStringContainsString('<li>', self::md("-\ta\n"));
    }
}
