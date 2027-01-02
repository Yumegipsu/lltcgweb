<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** Title-screen news: pictures inside posts, and the English set names the card lists show. */
final class NewsPostImagesGuardTest extends TestCase
{
    private const LOCALES = ['en', 'ja', 'es', 'ko', 'zh', 'th', 'pt', 'fr'];
    private const IMAGE_RE = '/!\[([^\]]*)\]\((news\/[A-Za-z0-9._-]+)\)/';

    private function root(): string
    {
        return dirname(__DIR__, 2);
    }

    /** @return array<string, array<string, mixed>> */
    private function posts(): array
    {
        $news = json_decode((string) file_get_contents($this->root() . '/news.json'), true);
        return array_column($news['posts'], null, 'id');
    }

    public function testNewestPostsShowTheSamePicturesInEachLanguage(): void
    {
        $posts = $this->posts();
        foreach (['2027-01-season-1' => 0, '2027-01-live-tour-update' => 4, '2026-12-live-tour' => 6, '2026-12-physical-collection' => 2, '2026-12-sunshine-duo' => 0] as $id => $count) {
            $this->assertArrayHasKey($id, $posts);
            $this->assertFileExists($this->root() . '/' . $posts[$id]['banner']);
            $want = null;
            foreach (self::LOCALES as $loc) {
                $this->assertNotSame('', trim((string) ($posts[$id]['title'][$loc] ?? '')), "$id title $loc");
                $body = (string) ($posts[$id]['body'][$loc] ?? '');
                preg_match_all(self::IMAGE_RE, $body, $m);
                $this->assertCount($count, $m[2], "$id $loc pictures");
                $this->assertSame($count, substr_count($body, '!['), "$id $loc: a picture the page would show as text");
                foreach ($m[1] as $caption) {
                    $this->assertNotSame('', trim($caption), "$id $loc caption");
                }
                // The pictures are screenshots, so every language has its own: news/<name>-<loc>.webp.
                $want ??= $m[2];
                $own = $loc === 'en' ? $want : preg_replace('/\.webp$/', "-$loc.webp", $want);
                $this->assertSame($own, $m[2], "$id $loc shows other pictures");
                foreach ($m[2] as $file) {
                    $this->assertFileExists($this->root() . '/' . $file);
                }
                if ($count > 0 && $loc !== 'en') {
                    $banner = (string) preg_replace('/\.webp$/', "-$loc.webp", $posts[$id]['banner']);
                    $this->assertSame($banner, $posts[$id]['banners'][$loc] ?? null, "$id $loc banner");
                    $this->assertFileExists($this->root() . '/' . $banner);
                }
            }
        }
    }

    public function testTheNewsPageDrawsPicturesFromTheNewsFolderOnly(): void
    {
        $js = (string) file_get_contents($this->root() . '/client/js/news.js');
        $this->assertStringContainsString('\]\((news\/[A-Za-z0-9._-]+)\)', $js);
        $this->assertStringContainsString('.replace(NEWS_IMAGE_RE,', $js);
        $this->assertStringContainsString('const src = bannerSrc(post);', $js);
        foreach (['shell.css', 'shell-all.css'] as $css) {
            $this->assertStringContainsString('.news-figure img{', (string) file_get_contents($this->root() . '/client/css/' . $css));
        }
    }

    public function testEveryCardSetHasAnEnglishName(): void
    {
        $html = (string) file_get_contents($this->root() . '/index.html');
        $this->assertSame(1, preg_match('/const CARD_LIST_PACK_NAME_EN = \{(.*?)\n\};/s', $html, $m));
        preg_match_all('/"booster_pack"\s*:\s*"((?:[^"\\\\]|\\\\.)*)"/u', (string) file_get_contents($this->root() . '/cards.json'), $packs);
        $names = array_unique(array_map(static fn(string $p): string => (string) json_decode('"' . $p . '"'), $packs[1]));
        $this->assertNotEmpty($names);
        foreach ($names as $name) {
            if (preg_match('/\p{Han}|\p{Hiragana}|\p{Katakana}/u', $name)) {
                $this->assertStringContainsString("'" . $name . "':", $m[1], $name);
            }
        }
    }
}
