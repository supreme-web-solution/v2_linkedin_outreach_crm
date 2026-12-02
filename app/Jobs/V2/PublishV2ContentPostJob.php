<?php

namespace App\Jobs\V2;

use App\Models\V2ContentPost;
use App\Models\V2IntegrationAccount;
use App\V2\Integrations\Unipile\UnipileException;
use App\V2\Integrations\Unipile\UnipileProvider;
use App\V2\Services\CloudinaryMediaService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class PublishV2ContentPostJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Publishing is never repeated automatically: a second attempt could post twice. */
    public int $tries = 1;

    public int $timeout = 180;

    /** Images above this size are re-saved as JPEG so the upload stays small. */
    private const MAX_IMAGE_BYTES = 1_000_000;

    private const MAX_IMAGE_SIDE = 2048;

    public function __construct(public readonly int $postId)
    {
        $this->onQueue('default');
    }

    public function handle(UnipileProvider $unipile, CloudinaryMediaService $cloudinary): void
    {
        // Publishing from the page runs inside the web request, which has a short default limit.
        if (! app()->runningInConsole() && function_exists('set_time_limit')) {
            @set_time_limit($this->timeout);
        }

        $post = V2ContentPost::find($this->postId);
        if (! $post || $post->status === 'published') {
            return;
        }

        if ($post->status === 'scheduled' && $post->scheduled_at && $post->scheduled_at->isFuture()) {
            return;
        }

        if (! in_array($post->status, ['scheduled', 'ready_to_publish', 'draft'], true)) {
            return;
        }

        $account = V2IntegrationAccount::query()
            ->where('user_id', $post->user_id)
            ->where('provider', 'linkedin')
            ->where('status', 'active')
            ->first();

        if (! $account) {
            Log::warning('[PublishPost] No active LinkedIn account', ['post_id' => $this->postId, 'user_id' => $post->user_id]);
            $post->update(['status' => 'failed', 'meta' => array_merge((array) $post->meta, [
                'publish_error' => 'No active LinkedIn account connected.',
            ])]);

            return;
        }

        $unipileAccountId = $account->meta['unipile_account_id'] ?? $account->provider_account_id;
        $attachments = $this->resolveAttachments($post, $cloudinary);

        try {
            $result = $unipile->createPost($unipileAccountId, $post->content, [
                'attachments' => $attachments,
            ]);
            // Accepted but not confirmed yet: it may well be live, so it must not be sent again.
            if (($result['object'] ?? null) === 'PostDraft') {
                $post->update([
                    'status' => 'ready_to_publish',
                    'meta' => array_merge((array) $post->meta, [
                        'publish_error' => null,
                        'publish_note' => 'LinkedIn has not confirmed this post yet. Check your profile before publishing it again.',
                        'linkedin_draft_id' => $result['id'] ?? null,
                    ]),
                ]);

                return;
            }

            $linkedinPostId = $result['id'] ?? $result['post_id'] ?? null;

            $post->update([
                'status' => 'published',
                'published_at' => now(),
                'meta' => array_merge((array) $post->meta, [
                    'publish_error' => null,
                    'publish_note' => null,
                    'linkedin_post_id' => $linkedinPostId,
                    'published_via' => 'unipile',
                    'published_at' => now()->toIso8601String(),
                ]),
            ]);

            Log::info('[PublishPost] Published successfully', [
                'post_id' => $this->postId,
                'linkedin_post_id' => $linkedinPostId,
            ]);
        } catch (\Throwable $e) {
            Log::error('[PublishPost] Failed to publish', [
                'post_id' => $this->postId,
                'user_id' => $post->user_id,
                'error' => $e->getMessage(),
            ]);

            if ($e instanceof UnipileException && $e->isDisconnectedAccount()) {
                $this->markDisconnected($account, $e);
            }

            // The failure is kept on the post and shown to the person; it is not an app crash.
            $post->update([
                'status' => 'failed',
                'meta' => array_merge((array) $post->meta, [
                    'publish_error' => $this->explain($e),
                ]),
            ]);
        } finally {
            foreach ($attachments as $attachment) {
                if (! empty($attachment['_temp']) && is_file($attachment['path'])) {
                    @unlink($attachment['path']);
                }
            }
        }
    }

    private function explain(\Throwable $e): string
    {
        if ($e instanceof ConnectionException) {
            return 'LinkedIn did not answer in time. Check your profile before trying again, in case the post went through.';
        }

        if (! $e instanceof UnipileException) {
            return 'Something went wrong while publishing. Please try again.';
        }

        if ($e->isDisconnectedAccount()) {
            return 'LinkedIn signed this account out. Reconnect it in Integrations, then publish again.';
        }

        if ($e->isServiceAccessError()) {
            return 'Publishing is temporarily unavailable. Please contact support.';
        }

        return match (true) {
            $e->statusCode === 403 => 'LinkedIn did not allow this post. Your account may be restricted; check it on LinkedIn.',
            $e->statusCode === 413, $e->statusCode === 415 => 'LinkedIn would not accept the attached file. Try a smaller or different image.',
            $e->statusCode === 429 => 'LinkedIn is limiting this account right now. Please try again later.',
            $e->statusCode >= 500 => 'LinkedIn could not be reached. Check your profile before trying again.',
            default => 'LinkedIn rejected the post: '.trim((string) preg_replace('/^Messaging error \(HTTP \d+\):?\s*/', '', $e->getMessage())),
        };
    }

    private function markDisconnected(V2IntegrationAccount $account, UnipileException $e): void
    {
        $account->update([
            'status' => 'disconnected',
            'meta' => array_merge((array) $account->meta, [
                'live_status' => 'disconnected',
                'disconnect_reason' => 'LinkedIn signed this account out. Reconnect it to keep publishing.',
                'disconnected_at' => now()->toIso8601String(),
                'disconnect_error' => $e->type(),
            ]),
        ]);
    }

    /**
     * @return list<array{path: string, filename: string, mime: string, _temp?: bool}>
     */
    private function resolveAttachments(V2ContentPost $post, CloudinaryMediaService $cloudinary): array
    {
        $meta = (array) $post->meta;
        $attachments = [];

        foreach ((array) ($meta['image_urls'] ?? []) as $url) {
            $file = $this->resolveCloudinaryUrl((string) $url, $cloudinary, 'image.jpg');
            if ($file) {
                $attachments[] = $file;
            }
        }

        if ($attachments === [] && ! empty($meta['ai_image_url'])) {
            $file = $this->resolveCloudinaryUrl((string) $meta['ai_image_url'], $cloudinary, 'ai-image.png');
            if ($file) {
                $attachments[] = $file;
            }
        }

        $videoUrl = (string) ($meta['video_url'] ?? '');
        if ($videoUrl !== '') {
            $file = $this->resolveCloudinaryUrl($videoUrl, $cloudinary, 'video.mp4');
            if ($file) {
                return [$file];
            }
        }

        return $attachments;
    }

    /**
     * @return array{path: string, filename: string, mime: string, _temp: bool}|null
     */
    private function resolveCloudinaryUrl(string $url, CloudinaryMediaService $cloudinary, string $fallbackName): ?array
    {
        $url = trim($url);
        if ($url === '') {
            return null;
        }

        try {
            $binary = $cloudinary->download($url);
        } catch (\Throwable) {
            return null;
        }

        $tmp = tempnam(sys_get_temp_dir(), 'pub_');
        if ($tmp === false) {
            return null;
        }

        file_put_contents($tmp, $binary);
        $mime = mime_content_type($tmp) ?: 'application/octet-stream';

        $smaller = $this->shrinkImage($binary, $mime);
        if ($smaller !== null) {
            file_put_contents($tmp, $smaller);
            $mime = 'image/jpeg';
            $fallbackName = pathinfo($fallbackName, PATHINFO_FILENAME).'.jpg';
        }

        return [
            'path' => $tmp,
            'filename' => $fallbackName,
            'mime' => $mime,
            '_temp' => true,
        ];
    }

    /** JPEG copy of a large still image, or null when the original should be sent as it is. */
    private function shrinkImage(string $binary, string $mime): ?string
    {
        if (strlen($binary) <= self::MAX_IMAGE_BYTES
            || ! in_array($mime, ['image/png', 'image/jpeg', 'image/webp'], true)
            || ! function_exists('imagecreatefromstring')) {
            return null;
        }

        $source = @imagecreatefromstring($binary);
        if ($source === false) {
            return null;
        }

        $width = imagesx($source);
        $height = imagesy($source);
        $scale = min(1, self::MAX_IMAGE_SIDE / max($width, $height));
        $targetWidth = max(1, (int) round($width * $scale));
        $targetHeight = max(1, (int) round($height * $scale));

        // JPEG has no transparency, so see-through areas become white.
        $canvas = imagecreatetruecolor($targetWidth, $targetHeight);
        imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255));
        imagecopyresampled($canvas, $source, 0, 0, 0, 0, $targetWidth, $targetHeight, $width, $height);

        ob_start();
        imagejpeg($canvas, null, 85);
        $jpeg = (string) ob_get_clean();

        return $jpeg !== '' && strlen($jpeg) < strlen($binary) ? $jpeg : null;
    }
}
