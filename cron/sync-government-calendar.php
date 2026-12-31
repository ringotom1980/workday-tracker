<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/db.php';

$startedAt = date('Y-m-d H:i:s');
$recordsProcessed = 0;
$status = 'failed';
$message = null;

function text_entity(string $value): string
{
    return html_entity_decode($value, ENT_QUOTES, 'UTF-8');
}

function normalize_csv(string $csv): string
{
    // The government feed is UTF-8. Validate all bytes instead of sampling;
    // a sliced sample can end inside a multibyte character.
    if (preg_match('//u', $csv) !== 1) {
        throw new RuntimeException('Calendar CSV is not valid UTF-8; import aborted.');
    }
    return preg_replace('/^\xEF\xBB\xBF/', '', $csv) ?? $csv;
}

function normalize_calendar_date(string $rawDate): ?DateTime
{
    $date = str_replace('-', '', trim($rawDate));
    if (!preg_match('/^\d{8}$/D', $date)) {
        return null;
    }
    $year = (int) substr($date, 0, 4);
    $month = (int) substr($date, 4, 2);
    $day = (int) substr($date, 6, 2);
    if ($year < 2000 || $year > 2100 || !checkdate($month, $day, $year)) {
        return null;
    }
    return DateTime::createFromFormat('!Ymd', $date) ?: null;
}

function parse_calendar_csv(string $csv): array
{
    $handle = fopen('php://temp', 'r+');
    if ($handle === false) {
        throw new RuntimeException('Cannot open temporary CSV stream.');
    }
    $records = [];
    try {
        fwrite($handle, normalize_csv($csv));
        rewind($handle);
        $headers = fgetcsv($handle, 0, ',', '"', '');
        if ($headers === false) {
            throw new RuntimeException('Invalid CSV header.');
        }
        $headers = array_map(static fn($header): string => trim((string) $header), $headers);
        $required = ['date', 'year', 'name', 'isholiday', 'holidaycategory', 'description'];
        if (count($headers) !== count(array_unique($headers)) || array_diff($required, $headers)) {
            throw new RuntimeException('Unexpected government calendar CSV schema; import aborted.');
        }
        $yes = text_entity('&#26159;');
        $no = text_entity('&#21542;');
        $makeup = text_entity('&#35036;&#34892;&#19978;&#29677;');
        while (($row = fgetcsv($handle, 0, ',', '"', '')) !== false) {
            if ($row === [null]) {
                continue;
            }
            if (count($row) !== count($headers)) {
                throw new RuntimeException('Calendar CSV row has incorrect column count.');
            }
            $record = array_combine($headers, array_map(static fn($value): string => trim((string) $value), $row));
            $date = normalize_calendar_date($record['date']);
            if (!$date || (string) $date->format('Y') !== $record['year']) {
                throw new RuntimeException('Invalid government calendar date/year.');
            }
            $key = $date->format('Y-m-d');
            if (isset($records[$key])) {
                throw new RuntimeException('Duplicate government calendar date: ' . $key);
            }
            if (!in_array($record['isholiday'], [$yes, $no], true)) {
                throw new RuntimeException('Unrecognized holiday flag for ' . $key);
            }
            $isHoliday = $record['isholiday'] === $yes;
            $isMakeupWorkday = strpos($record['holidaycategory'], $makeup) !== false;
            if ($isHoliday && $isMakeupWorkday) {
                throw new RuntimeException('Conflicting holiday and makeup flags for ' . $key);
            }
            $records[$key] = [
                'calendar_date' => $key,
                'year' => (int) $date->format('Y'),
                'month' => (int) $date->format('n'),
                'day' => (int) $date->format('j'),
                'is_holiday' => $isHoliday ? 1 : 0,
                'is_makeup_workday' => $isMakeupWorkday ? 1 : 0,
                'title' => $record['name'] !== '' ? $record['name'] : null,
                'description' => $record['description'] !== '' ? $record['description'] : null,
            ];
        }
    } finally {
        fclose($handle);
    }
    if (!$records) {
        throw new RuntimeException('No government calendar data; import aborted.');
    }
    // A published year must include its weekend entries, including makeup days.
    foreach (array_unique(array_column($records, 'year')) as $year) {
        $day = new DateTimeImmutable(sprintf('%04d-01-01', $year));
        while ((int) $day->format('Y') === $year) {
            if ((int) $day->format('N') >= 6 && !isset($records[$day->format('Y-m-d')])) {
                throw new RuntimeException('Incomplete calendar year ' . $year . '; import aborted.');
            }
            $day = $day->modify('+1 day');
        }
    }
    return array_values($records);
}

function download_calendar_csv(string $url): string
{
    $csv = @file_get_contents($url);
    if (is_string($csv) && trim($csv) !== '') {
        return $csv;
    }

    if (!function_exists('curl_init')) {
        throw new RuntimeException('Cannot download CSV. file_get_contents failed and cURL is not available.');
    }

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_TIMEOUT => 60,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_USERAGENT => 'workday-tracker-calendar-sync/1.0',
    ]);

    $body = curl_exec($ch);
    $error = curl_error($ch);
    $statusCode = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);

    if (!is_string($body) || trim($body) === '' || $statusCode >= 400) {
        throw new RuntimeException(sprintf('Cannot download CSV. HTTP=%d Error=%s', $statusCode, $error ?: 'empty response'));
    }

    return $body;
}

try {
    $dryRun = in_array('--dry-run', $argv ?? [], true);
    $csvPath = null;
    foreach ($argv ?? [] as $arg) {
        if (str_starts_with($arg, '--csv=')) {
            $csvPath = substr($arg, 6);
        }
    }
    $csv = $csvPath !== null ? file_get_contents($csvPath) : download_calendar_csv(GOVERNMENT_CALENDAR_CSV_URL);
    if (!is_string($csv)) {
        throw new RuntimeException('Cannot read calendar CSV.');
    }
    $records = parse_calendar_csv($csv);
    if ($dryRun) {
        echo json_encode([
            'records' => count($records),
            'holidays' => array_sum(array_column($records, 'is_holiday')),
            'makeup' => array_sum(array_column($records, 'is_makeup_workday')),
            'samples' => array_values(array_filter($records, static fn(array $r): bool =>
                in_array($r['calendar_date'], ['2025-02-08', '2026-01-01', '2026-12-25', '2026-12-26', '2026-12-27', '2027-01-01'], true))),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), PHP_EOL;
        exit(0);
    }
    $pdo = db();
    $pdo->beginTransaction();

    $stmt = $pdo->prepare(
        'INSERT INTO government_calendar
        (calendar_date, year, month, day, is_holiday, is_makeup_workday, source_type, source_name, title, description, source_url, source_updated_at)
        VALUES
        (:calendar_date, :year, :month, :day, :is_holiday, :is_makeup_workday, :source_type, :source_name, :title, :description, :source_url, :source_updated_at)
        ON DUPLICATE KEY UPDATE
          is_holiday = VALUES(is_holiday),
          is_makeup_workday = VALUES(is_makeup_workday),
          source_type = VALUES(source_type),
          source_name = VALUES(source_name),
          title = VALUES(title),
          description = VALUES(description),
          source_url = VALUES(source_url),
          source_updated_at = VALUES(source_updated_at)'
    );

    $sourceName = text_entity('&#26032;&#21271;&#24066;&#25919;&#24220;&#36039;&#26009;&#38283;&#25918;&#24179;&#33274;');
    foreach ($records as $record) {
        $stmt->execute([
            ':calendar_date' => $record['calendar_date'],
            ':year' => $record['year'],
            ':month' => $record['month'],
            ':day' => $record['day'],
            ':is_holiday' => $record['is_holiday'],
            ':is_makeup_workday' => $record['is_makeup_workday'],
            ':source_type' => 'csv',
            ':source_name' => $sourceName,
            ':title' => $record['title'],
            ':description' => $record['description'],
            ':source_url' => GOVERNMENT_CALENDAR_CSV_URL,
            ':source_updated_at' => date('Y-m-d H:i:s'),
        ]);
        $recordsProcessed++;
    }
    $pdo->commit();
    $status = 'success';
    $message = 'Sync completed.';
} catch (Throwable $exception) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }

    $message = $exception->getMessage();
    if ($dryRun ?? false) {
        fwrite(STDERR, $message . PHP_EOL);
        exit(1);
    }
} finally {
    try {
        db()->prepare(
            'INSERT INTO system_jobs (job_name, status, message, records_processed, started_at, finished_at)
             VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([
            'sync-government-calendar',
            $status,
            $message,
            $recordsProcessed,
            $startedAt,
            date('Y-m-d H:i:s'),
        ]);
    } catch (Throwable $exception) {
        fwrite(STDERR, $exception->getMessage() . PHP_EOL);
    }
}

echo sprintf("[%s] %s records=%d\n", $status, $message, $recordsProcessed);
exit($status === 'success' ? 0 : 1);
