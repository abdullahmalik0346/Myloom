<?php
/**
 * Turn a fragmented MP4 into an ordinary fast-start MP4.
 *
 * Chrome's MediaRecorder writes MP4 as fragments: a header that says the
 * duration is 0, then dozens of moof/mdat pairs, and no index anywhere. A
 * browser asked to play that has to walk the whole file, fragment by fragment,
 * before it can show the first frame. Measured on a real 2m22s recording on
 * the production host: 44 separate requests and 41-45 seconds before playback.
 *
 * This rewrites the file the way every web video is laid out: one moov at the
 * front with the real duration and complete sample tables (stts, stss, stsc,
 * stsz, stco), then one mdat holding the same bytes. Nothing is re-encoded —
 * the compressed audio and video are copied across untouched — so it runs on
 * shared hosting with no ffmpeg, and the result decodes to identical frames.
 *
 * Only box headers and the small index boxes are ever read into memory; the
 * media itself is copied in blocks, so a long recording costs no more memory
 * than a short one. The new file is written beside the old and swapped in with
 * rename(), so a viewer mid-stream keeps reading the old one and nobody ever
 * sees half a file.
 */
final class Mp4Faststart
{
    private const U32 = 0xFFFFFFFF;

    /**
     * Repair a file in place.
     *
     * @return array{status: string, reason?: string, before?: int, after?: int}
     *   status is 'repaired', 'skipped' (nothing to do, or a shape this does not
     *   handle — the file is left exactly as it was) or 'failed'.
     */
    public static function repair(string $path): array
    {
        if (!is_file($path) || !is_readable($path)) {
            return ['status' => 'failed', 'reason' => 'file not found'];
        }
        $src = @fopen($path, 'rb');
        if (!$src) {
            return ['status' => 'failed', 'reason' => 'cannot open file'];
        }
        $temp = null;
        try {
            $plan = self::plan($src, (int)filesize($path));
            if (isset($plan['skip'])) {
                return ['status' => 'skipped', 'reason' => $plan['skip']];
            }

            $temp = $path . '.faststart-' . bin2hex(random_bytes(4));
            $dst = @fopen($temp, 'wb');
            if (!$dst) {
                return ['status' => 'failed', 'reason' => 'cannot write beside the file'];
            }
            $written = self::write($src, $dst, $plan);
            fclose($dst);

            clearstatcache(true, $temp);
            if ($written !== $plan['outputSize'] || (int)filesize($temp) !== $plan['outputSize']) {
                @unlink($temp);
                return ['status' => 'failed', 'reason' => 'short write'];
            }
            fclose($src);
            $src = null;
            if (!@rename($temp, $path)) {
                @unlink($temp);
                return ['status' => 'failed', 'reason' => 'could not replace the file'];
            }
            return ['status' => 'repaired', 'before' => $plan['inputSize'], 'after' => $plan['outputSize']];
        } catch (Throwable $e) {
            if ($temp !== null) {
                @unlink($temp);
            }
            return ['status' => 'failed', 'reason' => $e->getMessage()];
        } finally {
            if ($src) {
                fclose($src);
            }
        }
    }

    /* --- Reading ------------------------------------------------------------ */

    /** Read the top level and every fragment's index, and work out the new file. */
    private static function plan($src, int $fileSize): array
    {
        $ftyp = null;
        $moov = null;
        $moofs = [];

        $pos = 0;
        while ($pos + 8 <= $fileSize) {
            [$type, $size, $header] = self::headerAt($src, $pos, $fileSize);
            if ($size < $header || $pos + $size > $fileSize) {
                return ['skip' => 'malformed box at ' . $pos];
            }
            if ($type === 'ftyp') {
                $ftyp = self::readAt($src, $pos, $size);
            } elseif ($type === 'moov') {
                $moov = self::readAt($src, $pos, $size);
            } elseif ($type === 'moof') {
                $moofs[] = ['pos' => $pos, 'bytes' => self::readAt($src, $pos, $size)];
            }
            $pos += $size;
        }

        if ($ftyp === null || $moov === null) {
            return ['skip' => 'not an MP4'];
        }
        if (!$moofs) {
            return ['skip' => 'already a regular MP4'];
        }

        $movie = self::parseMoov($moov);
        if (isset($movie['skip'])) {
            return $movie;
        }

        // Walk every fragment, building each track's sample tables as we go.
        $tracks = [];
        foreach ($movie['tracks'] as $id => $info) {
            $tracks[$id] = [
                'sizes' => '', 'count' => 0, 'duration' => 0,
                'stts' => [], 'ctts' => [], 'anyCto' => false, 'negativeCto' => false,
                'sync' => '', 'syncCount' => 0,
                'nextDts' => null,
            ];
        }
        $chunks = [];        // in file order: [trackId, srcOffset, length, sampleCount, sdi]

        foreach ($moofs as $moof) {
            $result = self::readFragment($moof['bytes'], $moof['pos'], $movie, $tracks, $chunks, $fileSize);
            if ($result !== null) {
                return ['skip' => $result];
            }
        }

        foreach ($tracks as $id => $t) {
            if ($t['count'] === 0) {
                return ['skip' => 'track ' . $id . ' has no samples'];
            }
        }

        $dataBytes = 0;
        foreach ($chunks as $c) {
            $dataBytes += $c[2];
        }

        // Build once with placeholder offsets to learn the moov's size, then
        // again with the real ones; the size cannot change between the two.
        // 32-bit chunk offsets unless the finished file would outgrow them —
        // judged on the new moov, which is the larger one.
        $wide = false;
        $newMoov = self::buildMoov($moov, $movie, $tracks, $chunks, false, 0, false);
        if (strlen($ftyp) + strlen($newMoov) + 8 + $dataBytes > self::U32) {
            $wide = true;
            $newMoov = self::buildMoov($moov, $movie, $tracks, $chunks, true, 0, false);
        }
        $mdatHeader = $wide ? 16 : 8;
        $dataStart = strlen($ftyp) + strlen($newMoov) + $mdatHeader;
        $newMoov = self::buildMoov($moov, $movie, $tracks, $chunks, $wide, $dataStart, true);

        return [
            'inputSize' => $fileSize,
            'ftyp' => $ftyp,
            'moov' => $newMoov,
            'chunks' => $chunks,
            'dataBytes' => $dataBytes,
            'wide' => $wide,
            'outputSize' => strlen($ftyp) + strlen($newMoov) + $mdatHeader + $dataBytes,
        ];
    }

    /** Header fields the rebuild needs, from the original moov. */
    private static function parseMoov(string $moov): array
    {
        $movie = ['timescale' => 0, 'tracks' => [], 'trex' => []];
        foreach (self::children($moov, 8, strlen($moov)) as [$type, $start, $body, $end]) {
            if ($type === 'mvhd') {
                $version = ord($moov[$body]);
                $movie['timescale'] = self::u32($moov, $body + ($version === 1 ? 20 : 12));
            } elseif ($type === 'trak') {
                $track = self::parseTrak($moov, $body, $end);
                if (isset($track['skip'])) {
                    return $track;
                }
                $movie['tracks'][$track['id']] = $track;
            } elseif ($type === 'mvex') {
                foreach (self::children($moov, $body, $end) as [$t2, $s2, $b2, $e2]) {
                    if ($t2 === 'trex') {
                        $id = self::u32($moov, $b2 + 4);
                        $movie['trex'][$id] = [
                            'sdi' => self::u32($moov, $b2 + 8),
                            'duration' => self::u32($moov, $b2 + 12),
                            'size' => self::u32($moov, $b2 + 16),
                            'flags' => self::u32($moov, $b2 + 20),
                        ];
                    }
                }
            }
        }
        if ($movie['timescale'] <= 0 || !$movie['tracks']) {
            return ['skip' => 'no usable movie header'];
        }
        return $movie;
    }

    private static function parseTrak(string $moov, int $body, int $end): array
    {
        $track = ['id' => 0, 'timescale' => 0, 'stsd' => null];
        foreach (self::children($moov, $body, $end) as [$type, $s, $b, $e]) {
            if ($type === 'tkhd') {
                $version = ord($moov[$b]);
                $track['id'] = self::u32($moov, $b + ($version === 1 ? 20 : 12));
            } elseif ($type === 'mdia') {
                foreach (self::children($moov, $b, $e) as [$t2, $s2, $b2, $e2]) {
                    if ($t2 === 'mdhd') {
                        $version = ord($moov[$b2]);
                        $track['timescale'] = self::u32($moov, $b2 + ($version === 1 ? 20 : 12));
                    } elseif ($t2 === 'minf') {
                        foreach (self::children($moov, $b2, $e2) as [$t3, $s3, $b3, $e3]) {
                            if ($t3 !== 'stbl') {
                                continue;
                            }
                            foreach (self::children($moov, $b3, $e3) as [$t4, $s4, $b4, $e4]) {
                                if ($t4 === 'stsd') {
                                    $track['stsd'] = substr($moov, $s4, $e4 - $s4);
                                }
                                // Samples already in the moov would need merging
                                // with the fragments; leave such files alone.
                                if ($t4 === 'stsz' && self::u32($moov, $b4 + 8) > 0) {
                                    return ['skip' => 'moov already holds samples'];
                                }
                            }
                        }
                    }
                }
            }
        }
        if ($track['id'] === 0 || $track['timescale'] <= 0 || $track['stsd'] === null) {
            return ['skip' => 'incomplete track header'];
        }
        return $track;
    }

    /**
     * Read one moof, appending its samples to the tracks and its runs to the
     * chunk list. Returns a reason to leave the file alone, or null.
     */
    private static function readFragment(string $moof, int $moofPos, array $movie, array &$tracks, array &$chunks, int $fileSize): ?string
    {
        $previousTrafEnd = null;

        foreach (self::children($moof, 8, strlen($moof)) as [$type, $s, $b, $e]) {
            if ($type !== 'traf') {
                continue;
            }
            $tfhd = null;
            $tfdt = null;
            $runs = [];
            foreach (self::children($moof, $b, $e) as [$t2, $s2, $b2, $e2]) {
                if ($t2 === 'tfhd') {
                    $tfhd = [$b2, $e2];
                } elseif ($t2 === 'tfdt') {
                    $version = ord($moof[$b2]);
                    $tfdt = $version === 1 ? self::u64($moof, $b2 + 4) : self::u32($moof, $b2 + 4);
                } elseif ($t2 === 'trun') {
                    $runs[] = [$b2, $e2];
                }
            }
            if ($tfhd === null) {
                return 'track fragment without tfhd';
            }

            // tfhd: track, base offset and defaults.
            [$hb] = $tfhd;
            $flags = self::u32($moof, $hb) & 0xFFFFFF;
            $id = self::u32($moof, $hb + 4);
            if (!isset($tracks[$id])) {
                return 'fragment for an unknown track';
            }
            $trex = $movie['trex'][$id] ?? ['sdi' => 1, 'duration' => 0, 'size' => 0, 'flags' => 0];
            $p = $hb + 8;
            $base = null;
            if ($flags & 0x1) { $base = self::u64($moof, $p); $p += 8; }
            $sdi = $trex['sdi'] ?: 1;
            if ($flags & 0x2) { $sdi = self::u32($moof, $p); $p += 4; }
            $defDuration = $trex['duration'];
            if ($flags & 0x8) { $defDuration = self::u32($moof, $p); $p += 4; }
            $defSize = $trex['size'];
            if ($flags & 0x10) { $defSize = self::u32($moof, $p); $p += 4; }
            $defFlags = $trex['flags'];
            if ($flags & 0x20) { $defFlags = self::u32($moof, $p); $p += 4; }
            if ($flags & 0x10000) {
                continue;                       // duration-is-empty: no samples here
            }
            if ($base === null) {
                // default-base-is-moof, or the first traf: the moof's own start.
                // Otherwise the data carries on from the previous traf's.
                $base = (($flags & 0x20000) || $previousTrafEnd === null) ? $moofPos : $previousTrafEnd;
            }

            // Each fragment says when its first sample is decoded (tfdt), and
            // Chrome's do not quite follow on from each other: measured on a
            // real recording, audio jumps ~2.5ms at nearly every boundary and
            // video by -23..+34ms. Those timestamps are what the browser plays
            // by now, so keep them — fold each jump into the duration of the
            // last sample before it, which is what a remux with ffmpeg does.
            $track = &$tracks[$id];
            if ($tfdt !== null) {
                if ($track['nextDts'] === null) {
                    if ($tfdt !== 0) {
                        unset($track);
                        return 'track ' . $id . ' does not start at zero';   // would need an edit list
                    }
                } elseif ($tfdt !== $track['duration']) {
                    if (!self::stretchLastSample($track, $tfdt - $track['duration'])) {
                        unset($track);
                        return 'track ' . $id . ' fragments overlap by more than a sample';
                    }
                }
            }

            $cursor = $base;
            foreach ($runs as [$rb]) {
                $vflags = self::u32($moof, $rb);
                $version = $vflags >> 24;
                $rflags = $vflags & 0xFFFFFF;
                $count = self::u32($moof, $rb + 4);
                $q = $rb + 8;
                if ($rflags & 0x1) {
                    $cursor = $base + self::s32($moof, $q);
                    $q += 4;
                }
                $firstFlags = null;
                if ($rflags & 0x4) { $firstFlags = self::u32($moof, $q); $q += 4; }
                if ($count === 0) {
                    continue;
                }

                $runStart = $cursor;
                $runBytes = 0;
                for ($i = 0; $i < $count; $i++) {
                    $duration = $defDuration;
                    if ($rflags & 0x100) { $duration = self::u32($moof, $q); $q += 4; }
                    $size = $defSize;
                    if ($rflags & 0x200) { $size = self::u32($moof, $q); $q += 4; }
                    $sampleFlags = ($i === 0 && $firstFlags !== null) ? $firstFlags : $defFlags;
                    if ($rflags & 0x400) {
                        $perSample = self::u32($moof, $q); $q += 4;
                        if (!($i === 0 && $firstFlags !== null)) { $sampleFlags = $perSample; }
                    }
                    $cto = 0;
                    if ($rflags & 0x800) {
                        $cto = $version === 1 ? self::s32($moof, $q) : self::u32($moof, $q);
                        $q += 4;
                    }

                    $track['count']++;
                    $track['sizes'] .= pack('N', $size);
                    $track['duration'] += $duration;
                    self::runLength($track['stts'], $duration);
                    self::runLength($track['ctts'], $cto);
                    if ($cto !== 0) { $track['anyCto'] = true; }
                    if ($cto < 0) { $track['negativeCto'] = true; }
                    if (!($sampleFlags & 0x10000)) {             // sample_is_non_sync_sample unset
                        $track['sync'] .= pack('N', $track['count']);
                        $track['syncCount']++;
                    }
                    $runBytes += $size;
                }

                if ($runStart < 0 || $runStart + $runBytes > $fileSize) {
                    unset($track);
                    return 'sample data outside the file';
                }
                $chunks[] = [$id, $runStart, $runBytes, $count, $sdi];
                $cursor = $runStart + $runBytes;
            }
            // The track starts at zero and has no gaps, so where it has got to
            // in time is exactly the sum of the durations counted so far.
            $track['nextDts'] = $track['duration'];
            unset($track);
            $previousTrafEnd = $cursor;
        }
        return null;
    }

    /* --- Building ----------------------------------------------------------- */

    private static function buildMoov(string $moov, array $movie, array $tracks, array $chunks, bool $wide, int $dataStart, bool $final): string
    {
        // Where each chunk will sit in the new file.
        $offsets = [];
        $at = $dataStart;
        foreach ($chunks as $i => $c) {
            $offsets[$i] = $at;
            $at += $c[2];
        }

        $longest = 0;
        foreach ($tracks as $id => $t) {
            $ts = $movie['tracks'][$id]['timescale'];
            $longest = max($longest, (int)round($t['duration'] * $movie['timescale'] / $ts));
        }

        $out = '';
        foreach (self::children($moov, 8, strlen($moov)) as [$type, $s, $b, $e]) {
            $box = substr($moov, $s, $e - $s);
            if ($type === 'mvhd') {
                $out .= self::withDuration($box, $longest, 'mvhd');
            } elseif ($type === 'trak') {
                $out .= self::buildTrak($box, $movie, $tracks, $chunks, $offsets, $wide, $final);
            } elseif ($type === 'mvex') {
                continue;                               // the fragments are gone
            } else {
                $out .= $box;
            }
        }
        return self::box('moov', $out);
    }

    private static function buildTrak(string $trak, array $movie, array $tracks, array $chunks, array $offsets, bool $wide, bool $final): string
    {
        $id = 0;
        foreach (self::children($trak, 8, strlen($trak)) as [$type, $s, $b, $e]) {
            if ($type === 'tkhd') {
                $version = ord($trak[$b]);
                $id = self::u32($trak, $b + ($version === 1 ? 20 : 12));
            }
        }
        $t = $tracks[$id];
        $info = $movie['tracks'][$id];
        $movieDuration = (int)round($t['duration'] * $movie['timescale'] / $info['timescale']);

        $out = '';
        foreach (self::children($trak, 8, strlen($trak)) as [$type, $s, $b, $e]) {
            $box = substr($trak, $s, $e - $s);
            if ($type === 'tkhd') {
                $out .= self::withDuration($box, $movieDuration, 'tkhd');
            } elseif ($type === 'mdia') {
                $out .= self::buildMdia($box, $t, $info, $id, $chunks, $offsets, $wide, $final);
            } else {
                $out .= $box;
            }
        }
        return self::box('trak', $out);
    }

    private static function buildMdia(string $mdia, array $t, array $info, int $id, array $chunks, array $offsets, bool $wide, bool $final): string
    {
        $out = '';
        foreach (self::children($mdia, 8, strlen($mdia)) as [$type, $s, $b, $e]) {
            $box = substr($mdia, $s, $e - $s);
            if ($type === 'mdhd') {
                $out .= self::withDuration($box, $t['duration'], 'mdhd');
            } elseif ($type === 'minf') {
                $minf = '';
                foreach (self::children($box, 8, strlen($box)) as [$t2, $s2, $b2, $e2]) {
                    $minf .= $t2 === 'stbl'
                        ? self::buildStbl($t, $info, $id, $chunks, $offsets, $wide, $final)
                        : substr($box, $s2, $e2 - $s2);
                }
                $out .= self::box('minf', $minf);
            } else {
                $out .= $box;
            }
        }
        return self::box('mdia', $out);
    }

    /** Complete sample tables for one track, pointing into the new mdat. */
    private static function buildStbl(array $t, array $info, int $id, array $chunks, array $offsets, bool $wide, bool $final): string
    {
        $stts = pack('N', count($t['stts']));
        foreach ($t['stts'] as [$n, $delta]) {
            $stts .= pack('NN', $n, $delta);
        }

        $ctts = '';
        if ($t['anyCto']) {
            $body = pack('N', count($t['ctts']));
            foreach ($t['ctts'] as [$n, $cto]) {
                $body .= pack('NN', $n, $cto & self::U32);
            }
            $ctts = self::fullBox('ctts', $t['negativeCto'] ? 1 : 0, 0, $body);
        }

        // Every sample a keyframe (audio) means no stss at all, by definition.
        $stss = $t['syncCount'] === $t['count']
            ? ''
            : self::fullBox('stss', 0, 0, pack('N', $t['syncCount']) . $t['sync']);

        // One chunk per original run: the samples stay in the same groups, in
        // the same order, interleaved with the other track as before.
        $stscEntries = [];
        $co = '';
        $chunkNumber = 0;
        foreach ($chunks as $i => $c) {
            if ($c[0] !== $id) {
                continue;
            }
            $chunkNumber++;
            // The measuring pass uses placeholder offsets; only the real ones
            // must fit. Never write a wrapped offset.
            if ($final && !$wide && $offsets[$i] > self::U32) {
                throw new RuntimeException('chunk offset beyond 32 bits');
            }
            $co .= $wide ? pack('J', $offsets[$i]) : pack('N', $offsets[$i]);
            $last = end($stscEntries);
            if ($last === false || $last[1] !== $c[3] || $last[2] !== $c[4]) {
                $stscEntries[] = [$chunkNumber, $c[3], $c[4]];
            }
        }
        $stsc = pack('N', count($stscEntries));
        foreach ($stscEntries as [$first, $perChunk, $sdi]) {
            $stsc .= pack('NNN', $first, $perChunk, $sdi);
        }

        return self::box('stbl',
            $info['stsd']
            . self::fullBox('stts', 0, 0, $stts)
            . $ctts
            . $stss
            . self::fullBox('stsc', 0, 0, $stsc)
            . self::fullBox('stsz', 0, 0, pack('NN', 0, $t['count']) . $t['sizes'])
            . self::fullBox($wide ? 'co64' : 'stco', 0, 0, pack('N', $chunkNumber) . $co)
        );
    }

    /** Write the duration into an mvhd, tkhd or mdhd, in its own version's width. */
    private static function withDuration(string $box, int $duration, string $type): string
    {
        $version = ord($box[8]);
        if ($version === 1) {
            $at = $type === 'tkhd' ? 8 + 28 : 8 + 24;
            return substr_replace($box, pack('J', $duration), $at, 8);
        }
        if ($duration > self::U32) {
            throw new RuntimeException('recording too long for a version-0 header');
        }
        $at = $type === 'tkhd' ? 8 + 20 : 8 + 16;
        return substr_replace($box, pack('N', $duration), $at, 4);
    }

    /* --- Writing ------------------------------------------------------------ */

    /** Write the new file; returns the number of bytes written. */
    private static function write($src, $dst, array $plan): int
    {
        $written = 0;
        $written += (int)fwrite($dst, $plan['ftyp']);
        $written += (int)fwrite($dst, $plan['moov']);
        $mdatHeader = $plan['wide']
            ? pack('N', 1) . 'mdat' . pack('J', 16 + $plan['dataBytes'])
            : pack('N', 8 + $plan['dataBytes']) . 'mdat';
        $written += (int)fwrite($dst, $mdatHeader);

        foreach ($plan['chunks'] as $c) {
            $copied = stream_copy_to_stream($src, $dst, $c[2], $c[1]);
            if ($copied !== $c[2]) {
                throw new RuntimeException('could not copy sample data');
            }
            $written += $copied;
        }
        fflush($dst);
        return $written;
    }

    /* --- Box primitives ----------------------------------------------------- */

    private static function headerAt($fh, int $pos, int $fileSize): array
    {
        fseek($fh, $pos);
        $raw = fread($fh, 16);
        if ($raw === false || strlen($raw) < 8) {
            return ['', 0, 8];
        }
        $size = self::u32($raw, 0);
        $type = substr($raw, 4, 4);
        if ($size === 1 && strlen($raw) >= 16) {
            return [$type, self::u64($raw, 8), 16];
        }
        if ($size === 0) {
            return [$type, $fileSize - $pos, 8];       // runs to the end of the file
        }
        return [$type, $size, 8];
    }

    private static function readAt($fh, int $pos, int $length): string
    {
        if ($length > 64 * 1024 * 1024) {
            throw new RuntimeException('index box implausibly large');
        }
        fseek($fh, $pos);
        $data = '';
        while (strlen($data) < $length) {
            $part = fread($fh, $length - strlen($data));
            if ($part === false || $part === '') {
                throw new RuntimeException('unexpected end of file');
            }
            $data .= $part;
        }
        return $data;
    }

    /** Child boxes of an in-memory box: [type, start, bodyStart, end]. */
    private static function children(string $buf, int $start, int $end): array
    {
        $out = [];
        $i = $start;
        while ($i + 8 <= $end) {
            $size = self::u32($buf, $i);
            $type = substr($buf, $i + 4, 4);
            $header = 8;
            if ($size === 1) {
                $size = self::u64($buf, $i + 8);
                $header = 16;
            } elseif ($size === 0) {
                $size = $end - $i;
            }
            if ($size < $header || $i + $size > $end) {
                throw new RuntimeException('malformed ' . $type . ' box');
            }
            $out[] = [$type, $i, $i + $header, $i + $size];
            $i += $size;
        }
        return $out;
    }

    private static function box(string $type, string $body): string
    {
        return pack('N', 8 + strlen($body)) . $type . $body;
    }

    private static function fullBox(string $type, int $version, int $flags, string $body): string
    {
        return self::box($type, chr($version) . substr(pack('N', $flags), 1) . $body);
    }

    /**
     * Lengthen (or shorten) the most recent sample by $delta ticks, so the next
     * one starts where its fragment says it does. Refuses rather than give a
     * sample a duration of zero or less.
     */
    private static function stretchLastSample(array &$track, int $delta): bool
    {
        $last = count($track['stts']) - 1;
        if ($last < 0) {
            return false;
        }
        [$count, $duration] = $track['stts'][$last];
        $stretched = $duration + $delta;
        if ($stretched < 1) {
            return false;
        }
        if ($count === 1) {
            $track['stts'][$last] = [1, $stretched];
        } else {
            $track['stts'][$last] = [$count - 1, $duration];
            $track['stts'][] = [1, $stretched];
        }
        $track['duration'] += $delta;
        return true;
    }

    private static function runLength(array &$runs, int $value): void
    {
        $last = count($runs) - 1;
        if ($last >= 0 && $runs[$last][1] === $value) {
            $runs[$last][0]++;
        } else {
            $runs[] = [1, $value];
        }
    }

    private static function u32(string $buf, int $at): int
    {
        return unpack('N', $buf, $at)[1];
    }

    private static function s32(string $buf, int $at): int
    {
        $v = unpack('N', $buf, $at)[1];
        return $v >= 0x80000000 ? $v - 0x100000000 : $v;
    }

    private static function u64(string $buf, int $at): int
    {
        return unpack('J', $buf, $at)[1];
    }
}
