<?php

declare(strict_types=1);

namespace OCA\StarRate\Notification;

use OCA\StarRate\AppInfo\Application;
use OCA\StarRate\Service\GuestActivityNotifier;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\L10N\IFactory;
use OCP\Notification\INotification;
use OCP\Notification\INotifier;
use OCP\Notification\UnknownNotificationException;

/**
 * Rendert die gesammelten Gast-Bewertungs-Benachrichtigungen,
 * z. B. „Jane hat 50 Bilder in Shooting-2024 bewertet".
 */
class Notifier implements INotifier
{
    public function __construct(
        private readonly IFactory      $l10nFactory,
        private readonly IURLGenerator $urlGenerator,
    ) {}

    public function getID(): string
    {
        return Application::APP_ID;
    }

    public function getName(): string
    {
        return $this->l10nFactory->get(Application::APP_ID)->t('StarRate');
    }

    public function prepare(INotification $notification, string $languageCode): INotification
    {
        if ($notification->getApp() !== Application::APP_ID
            || $notification->getSubject() !== GuestActivityNotifier::SUBJECT) {
            throw new UnknownNotificationException();
        }

        $l      = $this->l10nFactory->get(Application::APP_ID, $languageCode);
        $p      = $notification->getSubjectParameters();
        $guest  = trim((string) ($p['guest'] ?? ''));
        $count  = (int) ($p['count'] ?? 0);
        $folder = (string) ($p['folder'] ?? '');
        $path   = (string) ($p['path'] ?? '');

        if ($guest === '') {
            $guest = $l->t('Ein Gast');
        }

        $notification->setParsedSubject(
            $l->n('%1$s hat %n Bild in %2$s bewertet', '%1$s hat %n Bilder in %2$s bewertet', $count, [$guest, $folder])
        );
        $message = $l->t('Zeit, die Metadaten zu synchronisieren.');
        $stats   = $p['stats'] ?? null;
        if (is_array($stats)) {
            $lines = $this->statsLines($l, $stats);
            if ($lines !== []) {
                $message .= "\n\n" . implode("\n", $lines);
            }
        }
        $notification->setParsedMessage($message);

        $link = $path === '' || $path === '/'
            ? $this->urlGenerator->linkToRouteAbsolute('starrate.gallery.index')
            : $this->urlGenerator->linkToRouteAbsolute('starrate.gallery.folder', ['path' => ltrim($path, '/')]);
        $notification->setLink($link);
        $notification->setIcon(
            $this->urlGenerator->getAbsoluteURL($this->urlGenerator->imagePath(Application::APP_ID, 'app.svg'))
        );

        return $notification;
    }

    /**
     * Kurze Statistik aus GuestStatsService::aggregate, eine Zeile je Punkt, z. B.
     *   Aus 12 Favoriten mit Kameradaten:
     *   Meist zwischen 17:00 und 20:00 Uhr aufgenommen (75 %).
     *   Lieblingsbrennweite: 24-35 mm (75 %).
     */
    private function statsLines(IL10N $l, array $s): array
    {
        $n = (int) ($s['n'] ?? 0);
        if ($n <= 0) {
            return [];
        }

        $lines = [];

        if (isset($s['hours']['from'], $s['hours']['to'])) {
            $h = $s['hours'];
            $lines[] = $l->t('Meist zwischen %1$s und %2$s Uhr aufgenommen (%3$s).', [
                sprintf('%02d:00', (int) $h['from']),
                sprintf('%02d:00', (int) $h['to']),
                self::percent($h),
            ]);
        }

        if (isset($s['focal']['min'], $s['focal']['max'])) {
            $f     = $s['focal'];
            $range = $f['min'] === $f['max'] ? (string) $f['min'] : $f['min'] . '-' . $f['max'];
            $lines[] = $l->t('Lieblingsbrennweite: %1$s mm (%2$s).', [$range, self::percent($f)]);
        }

        if (isset($s['camera']['value'])) {
            $lines[] = $l->t('Lieblingskamera: %1$s (%2$s).', [(string) $s['camera']['value'], self::percent($s['camera'])]);
        }

        if (isset($s['lens']['value'])) {
            $lines[] = $l->t('Lieblingsobjektiv: %1$s (%2$s).', [(string) $s['lens']['value'], self::percent($s['lens'])]);
        }

        $settings = [];
        if (isset($s['aperture'])) {
            $settings[] = 'f/' . rtrim(rtrim(number_format((float) $s['aperture'], 1, '.', ''), '0'), '.');
        }
        if (isset($s['shutter'])) {
            $settings[] = $s['shutter'] . ' s';
        }
        if (isset($s['iso'])) {
            $settings[] = 'ISO ' . (int) $s['iso'];
        }
        if ($settings !== []) {
            $lines[] = $l->t('Typische Einstellungen: %s.', [implode(', ', $settings)]);
        }

        $orientation = match ($s['orientation']['value'] ?? null) {
            'portrait'  => $l->t('Meist Hochformat (%s).', [self::percent($s['orientation'])]),
            'landscape' => $l->t('Meist Querformat (%s).', [self::percent($s['orientation'])]),
            default     => null,
        };
        if ($orientation !== null) {
            $lines[] = $orientation;
        }

        if ($lines === []) {
            return [];
        }
        array_unshift($lines, $l->n('Aus %n Favorit mit Kameradaten:', 'Aus %n Favoriten mit Kameradaten:', $n));
        return $lines;
    }

    /** @param array{hits?: int, total?: int} $part */
    private static function percent(array $part): string
    {
        $total = max(1, (int) ($part['total'] ?? 1));
        return (int) round(100 * (int) ($part['hits'] ?? 0) / $total) . '%';
    }
}
