<?php

namespace Tests\Unit;

use App\Model\Post;
use App\Support\PostDateDetector;
use Carbon\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class PostDateDetectorTest extends TestCase
{
    private function makePost(string $header, string $news = ''): Post
    {
        return new Post(['header' => $header, 'news' => $news]);
    }

    #[Test]
    public function finds_date_inside_header_text(): void
    {
        $found = PostDateDetector::find($this->makePost('Theaterbesuch am 18.12.2026'), Carbon::create(2026, 11, 30));

        $this->assertNotNull($found);
        $this->assertSame('2026-12-18', $found['date']->toDateString());
        $this->assertTrue($found['in_header']);
    }

    #[Test]
    public function finds_date_in_html_news(): void
    {
        $found = PostDateDetector::find($this->makePost('Elternabend', '<p>Wir treffen uns am <strong>3.2.2027</strong> um 19 Uhr.</p>'), Carbon::create(2026, 11, 30));

        $this->assertSame('2027-02-03', $found['date']->toDateString());
        $this->assertFalse($found['in_header']);
    }

    #[Test]
    public function date_without_year_uses_next_occurrence(): void
    {
        $now = Carbon::create(2026, 11, 30);

        $this->assertSame('2026-12-18', PostDateDetector::find($this->makePost('Weihnachtsfeier am 18.12.'), $now)['date']->toDateString());
        $this->assertSame('2027-01-08', PostDateDetector::find($this->makePost('Schulstart am 8.1.'), $now)['date']->toDateString());
    }

    #[Test]
    public function ignores_invalid_dates_and_numbers(): void
    {
        $now = Carbon::create(2026, 11, 30);

        $this->assertNull(PostDateDetector::find($this->makePost('Version 1.2.3 und 31.02.2027'), $now));
        $this->assertNull(PostDateDetector::find($this->makePost('Preis 12.50 Euro'), $now));
        $this->assertNull(PostDateDetector::find($this->makePost('Keine Termine'), $now));
    }
}
