<?php
/**
 * Make recordings start playing straight away.
 *
 * Chrome records MP4 as a fragmented file with no index, which a browser has
 * to walk end to end before it can show the first frame (Mp4Faststart has the
 * measurements). This applies the repair where it belongs:
 *
 *  - a new recording, or a replacement file, just after its upload finishes —
 *    once the response has gone back to the browser, so stopping a recording
 *    never waits on it;
 *  - older recordings, in time-boxed batches, from the admin page.
 *
 * The repair swaps the file in with rename(), so a viewer already watching
 * keeps reading the old one and nobody ever sees half a file.
 */
final class MediaRepair
{
    /** @var int[] */
    private static array $queue = [];
    private static bool $scheduled = false;

    /** Repair a video's file once the current response has been sent. */
    public static function afterResponse(int $videoId): void
    {
        self::$queue[] = $videoId;
        if (!self::$scheduled) {
            self::$scheduled = true;
            register_shutdown_function([self::class, 'runQueued']);
        }
    }

    /** @internal Runs from the shutdown function registered above. */
    public static function runQueued(): void
    {
        $queue = array_unique(self::$queue);
        self::$queue = [];
        if (!$queue) {
            return;
        }
        // Hand the response back first: a long recording takes a few seconds
        // to copy, and the person who just pressed Stop should not wait on it.
        if (function_exists('fastcgi_finish_request')) {
            @fastcgi_finish_request();
        }
        @ignore_user_abort(true);
        @set_time_limit(0);

        foreach ($queue as $videoId) {
            try {
                self::video((int)$videoId);
            } catch (Throwable $e) {
                error_log('[myloom][faststart] video ' . $videoId . ': ' . $e->getMessage());
            }
        }
    }

    /**
     * Repair one video's file now.
     *
     * @return array{status: string, reason?: string, before?: int, after?: int}
     */
    public static function video(int $videoId): array
    {
        // SELECT *, not a column list: `kind` only exists once the screenshots
        // migration has run, and a site part-way through an update may not have
        // it yet. Naming it made this fail with "A database error occurred".
        $video = Db::one('SELECT * FROM videos WHERE id = ?', [$videoId]);
        if (!$video || ($video['kind'] ?? 'video') === 'image' || !str_contains((string)$video['mime'], 'mp4')) {
            return ['status' => 'skipped', 'reason' => 'not an MP4 recording'];
        }
        if ((string)$video['file_path'] === '') {
            return ['status' => 'skipped', 'reason' => 'no file'];
        }

        $result = Mp4Faststart::repair(Storage::abs((string)$video['file_path']));

        if ($result['status'] === 'repaired') {
            // The index adds a few kilobytes; keep the size and the
            // workspace's storage total honest about it.
            $after = (int)$result['after'];
            $before = (int)$video['size_bytes'];
            Db::transaction(static function () use ($video, $after, $before) {
                Db::update('videos', ['size_bytes' => $after], 'id = ?', [(int)$video['id']]);
                Db::run(
                    'UPDATE workspaces SET storage_used = GREATEST(0, CAST(storage_used AS SIGNED) - ? + ?) WHERE id = ?',
                    [$before, $after, (int)$video['workspace_id']]
                );
            });
        } elseif ($result['status'] === 'failed') {
            error_log('[myloom][faststart] ' . $video['uid'] . ': ' . ($result['reason'] ?? 'unknown'));
        }
        return $result;
    }

    /**
     * Work through MP4 recordings after $afterId, oldest first, for at most
     * $budget seconds. The caller carries on from the returned after_id until
     * nothing remains. Already-repaired files cost a header read and are
     * skipped, so running this twice is harmless.
     */
    public static function batch(int $afterId, float $budget): array
    {
        $started = microtime(true);
        $counts = ['repaired' => 0, 'skipped' => 0, 'failed' => 0];
        $last = $afterId;

        $rows = Db::all(
            "SELECT id FROM videos WHERE id > ? AND status = 'ready' AND mime LIKE '%mp4%' ORDER BY id LIMIT 100",
            [$afterId]
        );
        foreach ($rows as $row) {
            if (microtime(true) - $started > $budget) {
                break;
            }
            $result = self::video((int)$row['id']);
            $counts[$result['status']] = ($counts[$result['status']] ?? 0) + 1;
            $last = (int)$row['id'];
        }

        $remaining = (int)Db::value(
            "SELECT COUNT(*) FROM videos WHERE id > ? AND status = 'ready' AND mime LIKE '%mp4%'",
            [$last]
        );
        return ['after_id' => $last, 'remaining' => $remaining] + $counts;
    }
}
