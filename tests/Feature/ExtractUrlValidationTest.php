<?php

namespace Tests\Feature;

use App\Services\ActivityLoggerService;
use App\Services\YtDlpService;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

class ExtractUrlValidationTest extends TestCase
{
    public function test_accepts_x_app_web_and_future_url_formats(): void
    {
        $validUrls = [
            'https://x.com/elonmusk/status/1234567890123456789',
            'https://x.com/elonmusk/status/1234567890123456789/video/1',
            'https://x.com/elonmusk/status/1234567890123456789/video/1?s=46&t=AbCd+EfG/hij==',
            'https://x.com/i/web/status/1234567890123456789',
            'https://x.com/i/status/1234567890123456789/video/1',
            'https://mobile.x.com/user_name/status/1234567890123456789?s=46',
            'https://mobile.twitter.com/user_name/statuses/1234567890123456789',
            'https://m.twitter.com/user_name/status/1234567890123456789#m',
            'https://app.x.com/future/path/post/1234567890123456789?ref=share',
            'https://fxtwitter.com/user_name/status/1234567890123456789',
            'https://vxtwitter.com/user_name/status/1234567890123456789',
            'Check out this video https://x.com/elonmusk/status/1234567890123456789/video/1?s=46',
            'x.com/elonmusk/status/1234567890123456789',
        ];

        $ytDlp = Mockery::mock(YtDlpService::class);
        $ytDlp->shouldReceive('extract')->times(count($validUrls))->andReturn([
            'title'     => 'Test Video',
            'thumbnail' => 'https://pbs.twimg.com/thumb.jpg',
            'qualities' => [['label' => '720p', 'url' => 'https://video.twimg.com/v.mp4', 'ext' => 'mp4']],
        ]);
        $this->app->instance(YtDlpService::class, $ytDlp);

        $logger = Mockery::mock(ActivityLoggerService::class);
        $logger->shouldReceive('log')->times(count($validUrls));
        $this->app->instance(ActivityLoggerService::class, $logger);

        foreach ($validUrls as $url) {
            $response = $this->postJson('/api/extract', ['url' => $url]);
            $response->assertStatus(200);
        }
    }

    public function test_resolves_tco_and_future_x_redirect_urls(): void
    {
        Http::fake([
            'https://t.co/abc123XYZ' => Http::response('', 301, [
                'Location' => 'https://x.com/elonmusk/status/1234567890123456789/video/1?s=46',
            ]),
            'https://x.com/i/share/future123' => Http::response('', 302, [
                'Location' => 'https://x.com/elonmusk/status/9876543210987654321',
            ]),
        ]);

        $ytDlp = Mockery::mock(YtDlpService::class);
        $ytDlp->shouldReceive('extract')
            ->once()
            ->with('https://x.com/elonmusk/status/1234567890123456789/video/1?s=46')
            ->andReturn([
                'title'     => 'Test Video',
                'thumbnail' => 'https://pbs.twimg.com/thumb.jpg',
                'qualities' => [['label' => '720p', 'url' => 'https://video.twimg.com/v.mp4', 'ext' => 'mp4']],
            ]);
        $ytDlp->shouldReceive('extract')
            ->once()
            ->with('https://x.com/elonmusk/status/9876543210987654321')
            ->andReturn([
                'title'     => 'Future Redirect Video',
                'thumbnail' => 'https://pbs.twimg.com/thumb.jpg',
                'qualities' => [['label' => '720p', 'url' => 'https://video.twimg.com/v2.mp4', 'ext' => 'mp4']],
            ]);
        $this->app->instance(YtDlpService::class, $ytDlp);

        $logger = Mockery::mock(ActivityLoggerService::class);
        $logger->shouldReceive('log')->twice();
        $this->app->instance(ActivityLoggerService::class, $logger);

        $this->postJson('/api/extract', ['url' => 'https://t.co/abc123XYZ'])->assertStatus(200);
        $this->postJson('/api/extract', ['url' => 'https://x.com/i/share/future123'])->assertStatus(200);
    }

    public function test_rejects_non_twitter_urls_bare_hosts_and_external_tco(): void
    {
        Http::fake([
            'https://t.co/external1' => Http::response('', 302, [
                'Location' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
            ]),
        ]);

        $invalidUrls = [
            'https://youtube.com/watch?v=dQw4w9WgXcQ',
            'https://evil-x.com/user/status/1234567890',
            'https://x.com@evil.com/user/status/1234567890',
            'https://x.com/',
            'https://t.co/external1',
        ];

        foreach ($invalidUrls as $url) {
            $response = $this->postJson('/api/extract', ['url' => $url]);
            $response->assertStatus(422)
                ->assertJsonPath('message', 'The URL must be a valid twitter.com or x.com link.');
        }
    }
}
