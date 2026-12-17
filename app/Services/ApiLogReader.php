<?php

namespace App\Services;

/**
 * Reads the admin "Logovi" view's data back out of the daily log files
 * App\Http\Middleware\LogApiRequests writes (config/logging.php: the
 * "api_requests" and "payments" channels) - there is no database table
 * backing this anymore.
 *
 * Reads the file one line at a time (fopen/fgets), never the whole file
 * into memory (file()/file_get_contents() would), and caps both how many
 * lines it will scan and how many matches it keeps in memory - so a
 * pathologically large day's file on a busy production server degrades to
 * "shows the most recent N entries, marked as truncated", not a PHP
 * process that hangs or exhausts memory trying to read the whole thing.
 */
class ApiLogReader
{
    /**
     * Hard ceiling on lines read from disk per call, regardless of match
     * count - bounds worst-case time on a huge file. At a few hundred
     * bytes a line this is a sequential read of well under a gigabyte,
     * seconds not minutes.
     */
    private const MAX_LINES_SCANNED = 200_000;

    /**
     * Only the most recent N matches are kept in memory (a fixed-size
     * sliding window, oldest dropped as new ones come in) - bounds memory
     * use independently of file size. An operator almost always wants
     * recent entries first anyway, same expectation as `tail`.
     */
    private const MAX_MATCHES_KEPT = 2000;

    /**
     * @return array{
     *     entries: array<int, array<string, mixed>>,
     *     total: int,
     *     page: int,
     *     last_page: int,
     *     truncated: bool,
     *     exists: bool,
     * }
     */
    public function read(
        string $channel,
        string $date,
        ?string $search = null,
        bool $errorsOnly = false,
        int $page = 1,
        int $perPage = 50,
    ): array {
        $path = $this->filePath($channel, $date);

        if (! is_file($path) || ! is_readable($path)) {
            return $this->emptyResult(exists: is_file($path));
        }

        $handle = fopen($path, 'rb');

        if ($handle === false) {
            return $this->emptyResult(exists: true);
        }

        $matches = [];
        $linesScanned = 0;
        $truncated = false;

        try {
            while (($line = fgets($handle)) !== false) {
                $linesScanned++;

                if ($linesScanned > self::MAX_LINES_SCANNED) {
                    $truncated = true;
                    break;
                }

                $line = trim($line);

                if ($line === '') {
                    continue;
                }

                // Cheap substring check on the raw line before paying for a
                // JSON decode - one check here covers request id, path,
                // IP, error message, and both bodies at once, since
                // they're all serialized into this one line.
                if ($search !== null && $search !== '' && stripos($line, $search) === false) {
                    continue;
                }

                $entry = $this->decodeEntry($line);

                if ($entry === null) {
                    continue;
                }

                if ($errorsOnly && ($entry['status_code'] ?? 0) < 400) {
                    continue;
                }

                $matches[] = $entry;

                if (count($matches) > self::MAX_MATCHES_KEPT) {
                    array_shift($matches);
                }
            }
        } finally {
            fclose($handle);
        }

        // Collected oldest-to-newest (that's how the file is written) -
        // reverse once so the admin view reads newest-first, like before.
        $matches = array_reverse($matches);
        $total = count($matches);

        return [
            'entries' => array_slice($matches, ($page - 1) * $perPage, $perPage),
            'total' => $total,
            'page' => $page,
            'last_page' => max(1, (int) ceil($total / $perPage)),
            'truncated' => $truncated,
            'exists' => true,
        ];
    }

    /**
     * Every date that actually has a log file on disk for this channel,
     * most recent first - drives the admin view's date picker instead of
     * letting someone pick a date with nothing to show.
     *
     * @return array<int, string>
     */
    public function availableDates(string $channel, int $limit = 60): array
    {
        $files = glob(storage_path("logs/{$this->basename($channel)}-*.log")) ?: [];
        rsort($files);

        $dates = [];

        foreach ($files as $file) {
            if (preg_match('/(\d{4}-\d{2}-\d{2})\.log$/', $file, $match)) {
                $dates[] = $match[1];
            }

            if (count($dates) >= $limit) {
                break;
            }
        }

        return $dates;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decodeEntry(string $line): ?array
    {
        $decoded = json_decode($line, true);

        if (! is_array($decoded) || ! is_array($decoded['context'] ?? null)) {
            return null;
        }

        $entry = $decoded['context'];
        $entry['logged_at'] ??= $decoded['datetime'] ?? null;

        return $entry;
    }

    /**
     * @return array{entries: array<int, mixed>, total: int, page: int, last_page: int, truncated: bool, exists: bool}
     */
    private function emptyResult(bool $exists): array
    {
        return [
            'entries' => [],
            'total' => 0,
            'page' => 1,
            'last_page' => 1,
            'truncated' => false,
            'exists' => $exists,
        ];
    }

    private function filePath(string $channel, string $date): string
    {
        return storage_path("logs/{$this->basename($channel)}-{$date}.log");
    }

    private function basename(string $channel): string
    {
        return $channel === 'payments' ? 'payments' : 'api-requests';
    }
}
