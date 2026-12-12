<?php

declare(strict_types=1);

namespace OCA\StarRate\Service;

use OCP\Files\File;
use OCP\Files\IRootFolder;
use Psr\Log\LoggerInterface;

/**
 * Kurze Statistik zu den Favoriten eines Gasts (bewertet oder gepickt, nicht
 * abgelehnt) für die Sammelmeldung: Uhrzeit, Brennweite, Kamera, Objektiv usw.
 *
 * Liest nur EXIF-Kopfdaten (Brennweite, Blende, Zeit, ISO, Objektiv, Aufnahmezeit,
 * Ausrichtung). Die Bildinhalte selbst werden nicht ausgewertet.
 */
class GuestStatsService
{
    /** Höchstens so viele Dateien lesen, damit der Job kurz bleibt. */
    public const MAX_FILES = 500;
    /** EXIF steht am Dateianfang; mehr wird nicht gelesen. */
    private const HEAD_BYTES = 262144;
    /** Breite des Brennweitenbereichs in mm. */
    public const FOCAL_WINDOW = 15.0;
    /** Weniger Bilder mit EXIF ergeben keine sinnvolle Statistik. */
    public const MIN_PHOTOS = 3;

    public function __construct(
        private readonly IRootFolder     $rootFolder,
        private readonly TagService      $tagService,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * Statistik zu den gemeldeten Bildern eines Gasts. Abgelehnte Bilder (Reject)
     * und Bilder ohne Bewertung/Pick zählen nicht mit.
     *
     * @param int[] $fileIds
     * @return array<string, mixed>|null  null = zu wenig Daten
     */
    public function summarise(string $ownerId, array $fileIds): ?array
    {
        if ($fileIds === []) {
            return null;
        }
        $fileIds = array_slice(array_values(array_unique($fileIds)), 0, self::MAX_FILES);

        $tags = $this->tagService->getMetadataBatch(array_map('strval', $fileIds));
        $userFolder = $this->rootFolder->getUserFolder($ownerId);

        $photos = [];
        foreach ($fileIds as $id) {
            $meta = $tags[(string) $id] ?? null;
            if ($meta === null || $meta['pick'] === 'reject'
                || ((int) $meta['rating'] === 0 && $meta['pick'] !== 'pick')) {
                continue;
            }
            $node = $userFolder->getFirstNodeById((int) $id);
            if (!$node instanceof File) {
                continue;
            }
            $exif = $this->readExif($node);
            if ($exif !== null) {
                $photos[] = self::extract($exif);
            }
        }

        return self::aggregate($photos);
    }

    /**
     * Rohes EXIF-Array aus dem Dateianfang (JPEG und TIFF-basierte RAWs).
     */
    private function readExif(File $file): ?array
    {
        if (!function_exists('exif_read_data')) {
            return null;
        }
        try {
            $in = $file->fopen('r');
            if ($in === false) {
                return null;
            }
            $head = '';
            while (!feof($in) && strlen($head) < self::HEAD_BYTES) {
                $chunk = fread($in, self::HEAD_BYTES - strlen($head));
                if ($chunk === false || $chunk === '') {
                    break;
                }
                $head .= $chunk;
            }
            fclose($in);

            $mem = fopen('php://memory', 'r+b');
            if ($mem === false) {
                return null;
            }
            try {
                fwrite($mem, $head);
                rewind($mem);
                $exif = @exif_read_data($mem);
            } finally {
                fclose($mem);
            }
            return is_array($exif) ? $exif : null;
        } catch (\Throwable $e) {
            $this->logger->debug('StarRate GuestStatsService: no EXIF for file ' . $file->getId() . ' – ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Die für die Statistik nötigen Werte aus einem EXIF-Array.
     *
     * @return array{focal: ?float, aperture: ?float, exposure: ?float, iso: ?int, camera: ?string, lens: ?string, hour: ?int, portrait: ?bool}
     */
    public static function extract(array $exif): array
    {
        $iso = $exif['ISOSpeedRatings'] ?? $exif['PhotographicSensitivity'] ?? null;
        if (is_array($iso)) {
            $iso = reset($iso);
        }

        $lens = $exif['UndefinedTag:0xA434'] ?? $exif['LensModel'] ?? null;
        $lens = is_string($lens) ? trim(str_replace("\0", '', $lens)) : '';

        $make  = is_string($exif['Make'] ?? null) ? trim(str_replace("\0", '', $exif['Make'])) : '';
        $model = is_string($exif['Model'] ?? null) ? trim(str_replace("\0", '', $exif['Model'])) : '';
        // Viele Hersteller wiederholen die Marke im Modell („Canon" + „Canon EOS R5").
        $camera = $make !== '' && !str_starts_with(mb_strtolower($model), mb_strtolower(strtok($make, ' ') ?: $make))
            ? trim($make . ' ' . $model)
            : $model;
        if ($camera === '') {
            $camera = $make;
        }

        $hour = null;
        $when = (string) ($exif['DateTimeOriginal'] ?? $exif['DateTime'] ?? '');
        if (preg_match('/^\d{4}:\d{2}:\d{2} (\d{2}):/', $when, $m)) {
            $hour = (int) $m[1];
        }

        $w = (int) ($exif['ExifImageWidth'] ?? $exif['COMPUTED']['Width'] ?? 0);
        $h = (int) ($exif['ExifImageLength'] ?? $exif['COMPUTED']['Height'] ?? 0);
        $portrait = null;
        if ($w > 0 && $h > 0 && $w !== $h) {
            $portrait = $h > $w;
            if (in_array((int) ($exif['Orientation'] ?? 1), [5, 6, 7, 8], true)) {
                $portrait = !$portrait;
            }
        }

        return [
            'focal'    => self::positive(self::rational($exif['FocalLength'] ?? null)),
            'aperture' => self::positive(self::rational($exif['FNumber'] ?? null)),
            'exposure' => self::positive(self::rational($exif['ExposureTime'] ?? null)),
            'iso'      => is_numeric($iso) && (int) $iso > 0 ? (int) $iso : null,
            'camera'   => $camera === '' ? null : mb_substr($camera, 0, 80),
            'lens'     => $lens === '' ? null : mb_substr($lens, 0, 80),
            'hour'     => $hour !== null && $hour < 24 ? $hour : null,
            'portrait' => $portrait,
        ];
    }

    /**
     * Fasst die Werte zusammen. Jeder Eintrag fehlt, wenn es dafür zu wenig Daten gibt.
     *
     * @param array<int, array> $photos  Ergebnisse von extract()
     * @return array<string, mixed>|null
     */
    public static function aggregate(array $photos): ?array
    {
        $photos = array_values(array_filter(
            $photos,
            fn(array $p) => $p['focal'] !== null || $p['aperture'] !== null || $p['exposure'] !== null || $p['iso'] !== null
        ));
        $n = count($photos);
        if ($n < self::MIN_PHOTOS) {
            return null;
        }

        $stats = ['n' => $n];

        $focals = array_values(array_filter(array_column($photos, 'focal'), fn($v) => $v !== null));
        if ($focals !== []) {
            $stats['focal'] = self::focalWindow($focals);
        }

        $apertures = array_values(array_filter(array_column($photos, 'aperture'), fn($v) => $v !== null));
        if ($apertures !== []) {
            $stats['aperture'] = round(self::median($apertures), 1);
        }

        $exposures = array_values(array_filter(array_column($photos, 'exposure'), fn($v) => $v !== null));
        if ($exposures !== []) {
            $stats['shutter'] = self::formatShutter(self::median($exposures));
        }

        $isos = array_values(array_filter(array_column($photos, 'iso'), fn($v) => $v !== null));
        if ($isos !== []) {
            $stats['iso'] = (int) round(self::median($isos));
        }

        $hours = array_values(array_filter(array_column($photos, 'hour'), fn($v) => $v !== null));
        if ($hours !== []) {
            $window = self::hourWindow($hours);
            if ($window !== null) {
                $stats['hours'] = $window;
            }
        }

        // Kamera und Objektiv nur, wenn mehr als eins im Spiel war.
        foreach (['camera', 'lens'] as $key) {
            $top = self::mostCommon(array_column($photos, $key));
            if ($top !== null && $top['distinct'] > 1) {
                unset($top['distinct']);
                $stats[$key] = $top;
            }
        }

        $orient = array_map(
            fn($p) => $p === null ? null : ($p ? 'portrait' : 'landscape'),
            array_column($photos, 'portrait')
        );
        $o = self::dominant($orient);
        if ($o !== null) {
            $stats['orientation'] = $o;
        }

        return $stats;
    }

    /**
     * Brennweitenbereich (höchstens FOCAL_WINDOW mm breit) mit den meisten Bildern.
     *
     * @param float[] $focals
     * @return array{min: int, max: int, hits: int, total: int}
     */
    public static function focalWindow(array $focals): array
    {
        sort($focals);
        $count = count($focals);
        $best  = ['min' => $focals[0], 'max' => $focals[0], 'hits' => 0];
        $j = 0;
        for ($i = 0; $i < $count; $i++) {
            while ($j < $count && $focals[$j] - $focals[$i] <= self::FOCAL_WINDOW) {
                $j++;
            }
            $hits = $j - $i;
            $span = $focals[$j - 1] - $focals[$i];
            // Mehr Treffer gewinnt; bei Gleichstand der engere Bereich.
            if ($hits > $best['hits'] || ($hits === $best['hits'] && $span < $best['max'] - $best['min'])) {
                $best = ['min' => $focals[$i], 'max' => $focals[$j - 1], 'hits' => $hits];
            }
        }
        return [
            'min'   => (int) round($best['min']),
            'max'   => (int) round($best['max']),
            'hits'  => $best['hits'],
            'total' => $count,
        ];
    }

    /**
     * Kürzester Uhrzeit-Bereich (volle Stunden, auch über Mitternacht), in dem
     * mindestens die Hälfte der Bilder entstand. null, wenn das mehr als 6 Stunden sind.
     *
     * @param int[] $hours
     * @return array{from: int, to: int, hits: int, total: int}|null  to = exklusive Endstunde
     */
    public static function hourWindow(array $hours): ?array
    {
        $total = count($hours);
        if ($total === 0) {
            return null;
        }
        $perHour = array_fill(0, 24, 0);
        foreach ($hours as $h) {
            $perHour[$h % 24]++;
        }
        for ($width = 1; $width <= 6; $width++) {
            $best = null;
            for ($from = 0; $from < 24; $from++) {
                $hits = 0;
                for ($k = 0; $k < $width; $k++) {
                    $hits += $perHour[($from + $k) % 24];
                }
                if ($best === null || $hits > $best['hits']) {
                    $best = ['from' => $from, 'to' => ($from + $width) % 24, 'hits' => $hits, 'total' => $total];
                }
            }
            if ($best['hits'] * 2 >= $total) {
                return $best;
            }
        }
        return null;
    }

    /**
     * Häufigster Wert mit Anzahl und Zahl der verschiedenen Werte.
     *
     * @param array<int, string|null> $values
     * @return array{value: string, hits: int, total: int, distinct: int}|null
     */
    private static function mostCommon(array $values): ?array
    {
        $values = array_values(array_filter($values, fn($v) => $v !== null));
        if ($values === []) {
            return null;
        }
        $counts = array_count_values($values);
        arsort($counts);
        $value = (string) array_key_first($counts);
        return ['value' => $value, 'hits' => $counts[$value], 'total' => count($values), 'distinct' => count($counts)];
    }

    /**
     * Häufigster Wert, wenn er mindestens die Hälfte der bekannten Werte ausmacht.
     *
     * @param array<int, string|null> $values
     * @return array{value: string, hits: int, total: int}|null
     */
    private static function dominant(array $values): ?array
    {
        $top = self::mostCommon($values);
        if ($top === null || $top['hits'] * 2 < $top['total']) {
            return null;
        }
        unset($top['distinct']);
        return $top;
    }

    /** Belichtungszeit lesbar: 1/250 bzw. 2 (Sekunden). */
    public static function formatShutter(float $seconds): string
    {
        if ($seconds >= 1) {
            $s = round($seconds, 1);
            return $s == (int) $s ? (string) (int) $s : (string) $s;
        }
        return '1/' . (int) round(1 / $seconds);
    }

    /** @param array<int, int|float> $values */
    private static function median(array $values): float
    {
        sort($values);
        $c   = count($values);
        $mid = intdiv($c, 2);
        return $c % 2 ? (float) $values[$mid] : ($values[$mid - 1] + $values[$mid]) / 2;
    }

    /** EXIF-Rational ("50/1") oder Zahl → float. */
    private static function rational(mixed $value): ?float
    {
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }
        if (!is_string($value)) {
            return null;
        }
        if (preg_match('#^\s*(\d+(?:\.\d+)?)\s*/\s*(\d+(?:\.\d+)?)\s*$#', $value, $m)) {
            return (float) $m[2] > 0 ? (float) $m[1] / (float) $m[2] : null;
        }
        return is_numeric($value) ? (float) $value : null;
    }

    private static function positive(?float $v): ?float
    {
        return $v !== null && $v > 0 && is_finite($v) ? $v : null;
    }
}
